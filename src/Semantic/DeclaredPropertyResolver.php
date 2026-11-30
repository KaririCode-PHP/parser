<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\ClassNode;
use KaririCode\Parser\AST\Decl\MethodNode;
use KaririCode\Parser\AST\Decl\PropertyNode;
use KaririCode\Parser\AST\Decl\TraitUseNode;
use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\Visibility;

/**
 * Bounded resolution of ordinary public properties in a closed global class set.
 *
 * Preconditions: caller supplies complete compiler-valid declarations from
 * unconditional global scope and certifies allocation/ambient effects separately.
 * Thread-safety: immutable.
 * Side effects: none; does not invoke reflection, autoload or source code.
 * Example: resolve an inherited property to its declaring class.
 * References: PHP inheritance, property visibility and property hooks.
 */
final readonly class DeclaredPropertyResolver
{
    private const int MAX_CLASSES = 256;
    private const int MAX_DEPTH = 64;
    private const int MAX_MEMBERS = 256;

    /** @param array<string, ClassNode> $classes */
    private function __construct(private array $classes, private ?NominalTypeIndex $index = null) {}

    public static function fromGlobalBlock(BlockNode $block): ?self
    {
        $classes = [];

        foreach ($block->statements() as $node) {
            if (!$node instanceof ClassNode || $node->isAnonymous()) {
                return null;
            }

            $name = self::normalize($node->name());

            if (isset($classes[$name]) || count($classes) >= self::MAX_CLASSES) {
                return null;
            }

            $classes[$name] = $node;
        }

        return new self($classes);
    }

    public static function fromIndex(NominalTypeIndex $index): self
    {
        return new self([], $index);
    }

    public function resolve(PropertyAccessNode $access, AbstractType $receiver): ?ResolvedProperty
    {
        $class = $receiver->exactClass();

        if ($class === null || $access->isNullSafe() || $access->nameExpression() !== null) {
            return null;
        }

        $lineage = $this->resolvedLineage($class);

        if ($lineage === null) {
            return null;
        }

        foreach ($lineage as $owner => $declaration) {
            $property = self::findProperty($declaration, $access->property());

            if ($property !== null) {
                return $this->resolvedProperty(owner: $owner, property: $property, declaration: $declaration);
            }
        }

        return null;
    }

    private function resolvedProperty(string $owner, PropertyNode $property, ClassNode $declaration): ?ResolvedProperty
    {
        if (!self::ordinary($property)) {
            return null;
        }

        $nominal = $this->index?->declaration($owner);
        $resolver = $this->index === null || $nominal === null ? null : new NominalTypeResolver($this->index, $nominal);

        return new ResolvedProperty(
            owner: $owner,
            declaration: $property,
            readonlyClass: $declaration->isReadonly(),
            nominal: $resolver,
        );
    }

    /** @return array<string, ClassNode>|null */
    private function resolvedLineage(string $class): ?array
    {
        $lineage = $this->index === null ? $this->lineage($class) : $this->index->classLineage($class);

        if ($lineage === null) {
            return null;
        }

        foreach ($lineage as $declaration) {
            if (!self::supportedClass($declaration)) {
                return null;
            }
        }

        return $lineage;
    }

    /** @return array<string, ClassNode>|null */
    private function lineage(string $name): ?array
    {
        $lineage = [];

        while (true) {
            $name = self::normalize($name);
            $class = $this->classes[$name] ?? null;

            if ($class === null || isset($lineage[$name]) || count($lineage) >= self::MAX_DEPTH || !self::supportedClass($class)) {
                return null;
            }

            $lineage[$name] = $class;
            $parent = $class->extends_();

            if ($parent === null) {
                return $lineage;
            }

            if (!$parent instanceof NameNode) {
                return null;
            }

            $name = $parent->name();
        }
    }

    private static function supportedClass(ClassNode $class): bool
    {
        if (count($class->members()) > self::MAX_MEMBERS) {
            return false;
        }

        foreach ($class->members() as $member) {
            if ($member instanceof TraitUseNode || ($member instanceof MethodNode && !self::supportedMethod($member))) {
                return false;
            }
        }

        return true;
    }

    private static function supportedMethod(MethodNode $method): bool
    {
        if (in_array(needle: strtolower($method->name()), haystack: ['__get', '__set', '__isset', '__unset'], strict: true)) {
            return false;
        }

        foreach ($method->params() as $parameter) {
            if ($parameter->isPromoted()) {
                return false;
            }
        }

        return true;
    }

    private static function findProperty(ClassNode $class, string $name): ?PropertyNode
    {
        foreach ($class->members() as $member) {
            if ($member instanceof PropertyNode && $member->name() === $name) {
                return $member;
            }
        }

        return null;
    }

    private static function ordinary(PropertyNode $property): bool
    {
        return $property->visibility() === Visibility::Public && !$property->isStatic()
            && !$property->isAbstract() && $property->isTraditional();
    }

    private static function normalize(string $name): string
    {
        return strtolower(ltrim($name, '\\'));
    }
}
