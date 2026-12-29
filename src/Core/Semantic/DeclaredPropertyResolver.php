<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Decl\TraitUseNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\Visibility;

/**
 * Bounded resolution of ordinary properties in a known class hierarchy.
 *
 * Preconditions: caller supplies complete compiler-valid declarations from
 * unconditional global scope and certifies allocation/ambient effects separately.
 * Thread-safety: immutable.
 * Side effects: none; does not invoke reflection, autoload or source code.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\DeclaredPropertyResolver;
 *
 * $parser = new PhpParser();
 * $unit = $parser->parse('<?php class Model { public int $id; } class Order extends Model {}')->ast;
 * assert($unit instanceof BlockNode);
 * $access = $parser->parse('<?php $order->id;')->ast?->children()[0]->children()[0];
 * assert($access instanceof PropertyAccessNode);
 *
 * $resolver = DeclaredPropertyResolver::fromGlobalBlock($unit);
 * $property = $resolver?->resolve($access, AbstractType::exactObject('Order'));
 * assert($property !== null && strcasecmp($property->owner, 'Model') === 0);
 * ```
 *
 * References: PHP inheritance, property visibility and property hooks.
 *
 * @experimental
 */
final readonly class DeclaredPropertyResolver
{
    private const int MAX_CLASSES = 256;
    private const int MAX_DEPTH = 64;
    private const int MAX_MEMBERS = 256;

    /** @param array<string, ClassNode> $classes */
    private function __construct(
        private array $classes,
        private ?NominalTypeIndex $index = null,
        private ?string $scope = null,
    ) {}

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

    /** The caller certifies the lexical class scope of all analysed accesses. */
    public static function fromIndex(NominalTypeIndex $index, ?string $scope = null): self
    {
        if ($scope !== null) {
            $declaration = $index->declaration($scope);

            if ($declaration === null || !$declaration->node instanceof ClassNode) {
                throw new \InvalidArgumentException('Property scope must be a known class');
            }

            $scope = $declaration->name;
        }

        return new self(classes: [], index: $index, scope: $scope);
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

        return $this->select($lineage, $access->property());
    }

    /** @param array<string, ClassNode> $lineage */
    private function select(array $lineage, string $name): ?ResolvedProperty
    {
        $scope = $this->scope;

        if ($scope !== null && isset($lineage[$scope])) {
            $private = self::findProperty($lineage[$scope], $name);

            if ($private !== null && $private->visibility() === Visibility::Private) {
                return $this->resolvedProperty(owner: $scope, property: $private, declaration: $lineage[$scope]);
            }
        }

        foreach ($lineage as $owner => $declaration) {
            $property = self::findProperty($declaration, $name);

            if ($property !== null) {
                return $this->resolvedProperty(owner: $owner, property: $property, declaration: $declaration);
            }
        }

        return null;
    }

    private function resolvedProperty(string $owner, PropertyNode $property, ClassNode $declaration): ?ResolvedProperty
    {
        if (!self::ordinary($property) || !$this->accessible($property->visibility(), $owner)) {
            return null;
        }

        $nominal = $this->index?->declaration($owner);
        $resolver = $this->index === null || $nominal === null ? null : new NominalTypeResolver($this->index, $nominal);

        return new ResolvedProperty(
            owner: $owner,
            declaration: $property,
            readonlyClass: $declaration->isReadonly(),
            nominal: $resolver,
            writeAccessible: $this->accessible($property->writeVisibility() ?? $property->visibility(), $owner),
        );
    }

    private function accessible(Visibility $visibility, string $owner): bool
    {
        if ($visibility === Visibility::Public) {
            return true;
        }

        if ($this->scope === null || $this->index === null) {
            return false;
        }

        if ($visibility === Visibility::Private) {
            return $this->scope === $owner;
        }

        return $this->index->isSubtype($this->scope, $owner) === true
            || $this->index->isSubtype($owner, $this->scope) === true;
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
        return !$property->isStatic() && !$property->isAbstract() && $property->isTraditional();
    }

    private static function normalize(string $name): string
    {
        return strtolower(ltrim($name, '\\'));
    }
}
