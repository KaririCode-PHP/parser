<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;

/**
 * Proves that every possible runtime value satisfies a declared PHP type.
 *
 * Preconditions: owner and optional late-static class are canonical names;
 * no coercion, open-world class enumeration or runtime reflection is assumed.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\ClassNode;
 * use KaririCode\Parser\Core\AST\Decl\MethodNode;
 * use KaririCode\Parser\Core\AST\Decl\TypeNode;
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
 * use KaririCode\Parser\Core\Semantic\NominalTypeResolver;
 *
 * $source = '<?php interface Payable {} class Invoice implements Payable {'
 *     . ' function pay(self&Payable $invoice) {} }';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $index = NominalTypeIndex::fromBlock($ast);
 * $owner = $index?->declaration('Invoice');
 * assert($index !== null && $owner !== null);
 * $class = $ast->children()[1];
 * assert($class instanceof ClassNode);
 * $method = $class->members()[0];
 * assert($method instanceof MethodNode);
 * $type = $method->params()[0]->type();
 * assert($type instanceof TypeNode);
 *
 * $resolver = new NominalTypeResolver($index, $owner);
 *
 * assert($resolver->resolveName('self') === 'invoice');
 * assert($resolver->accepts($type, AbstractType::exactObject('Invoice')));
 * ```
 *
 * References: PHP union, intersection, DNF and relative class types.
 *
 * @experimental
 */
final readonly class NominalTypeResolver
{
    private const int MAX_DEPTH = 8;
    private const int MAX_PARTS = 32;
    private const int MAX_TYPE_VISITS = 1024;

    public function __construct(
        private NominalTypeIndex $index,
        private NominalDeclaration $owner,
        private ?string $lateStatic = null,
    ) {}

    public function resolveName(string $name): ?string
    {
        return match (strtolower($name)) {
            'self' => $this->owner->name,
            'parent' => $this->owner->parentClass(),
            'static' => $this->resolvedStatic(),
            default => $this->owner->context->resolve($name),
        };
    }

    private function resolvedStatic(): ?string
    {
        return $this->lateStatic !== null && $this->index->isSubtype($this->lateStatic, $this->owner->name) === true
            ? NominalNameContext::normalize($this->lateStatic) : null;
    }

    public function accepts(TypeNode $type, AbstractType $value): bool
    {
        $visits = 0;

        if ($value->isBottom() || !self::supportedType(type: $type, depth: 0, visits: $visits)) {
            return false;
        }

        foreach (Kind::cases() as $kind) {
            if ($value->contains($kind) && !$this->acceptsKind(type: $type, value: $value, kind: $kind)) {
                return false;
            }
        }

        return true;
    }

    /** Check the complete shape once, even when a union arm would short-circuit. */
    private static function supportedType(TypeNode $type, int $depth, int &$visits): bool
    {
        if (++$visits > self::MAX_TYPE_VISITS || $depth > self::MAX_DEPTH || count($type->parts()) > self::MAX_PARTS) {
            return false;
        }

        if (!$type->isUnion() && !$type->isIntersection()) {
            return true;
        }

        return self::supportedParts(type: $type, depth: $depth, visits: $visits);
    }

    private static function supportedParts(TypeNode $type, int $depth, int &$visits): bool
    {
        $parts = $type->parts();

        if ($parts === []) {
            return false;
        }

        foreach ($parts as $part) {
            if (!$part instanceof TypeNode || !self::supportedType(type: $part, depth: $depth + 1, visits: $visits)) {
                return false;
            }
        }

        return true;
    }

    private function acceptsKind(TypeNode $type, AbstractType $value, Kind $kind): bool
    {
        $classes = $kind === Kind::Object_ ? $value->exactClasses() : null;

        if ($classes === null) {
            return $this->atom(type: $type, kind: $kind, class: null);
        }

        foreach ($classes as $class) {
            if (!$this->atom(type: $type, kind: $kind, class: $class)) {
                return false;
            }
        }

        return true;
    }

    /** supportedType() has bounded the depth and the parts of the whole type. */
    private function atom(TypeNode $type, Kind $kind, ?string $class): bool
    {
        if ($type->isUnion() || $type->isIntersection()) {
            return $this->compound(type: $type, kind: $kind, class: $class);
        }

        if ($type->isNullable() && $kind === Kind::Null_) {
            return true;
        }

        $builtin = self::builtin($type->name(), $kind);

        if ($builtin !== null) {
            return $builtin;
        }

        return $kind === Kind::Object_ && $this->acceptsClass($type->name(), $class);
    }

    private function acceptsClass(string $name, ?string $class): bool
    {
        $target = $this->resolveName($name);

        return $class !== null && $target !== null && $this->index->isSubtype($class, $target) === true;
    }

    private function compound(TypeNode $type, Kind $kind, ?string $class): bool
    {
        $parts = $type->parts();

        if ($parts === []) {
            return false;
        }

        $union = $type->isUnion();

        foreach ($parts as $part) {
            if (!$part instanceof TypeNode) {
                return false;
            }

            if ($this->atom(type: $part, kind: $kind, class: $class) === $union) {
                return $union;
            }
        }

        return !$union;
    }

    private static function builtin(string $name, Kind $kind): ?bool
    {
        return match (strtolower($name)) {
            'mixed' => true,
            'int' => $kind === Kind::Integer,
            'float' => $kind === Kind::Float_,
            'string' => $kind === Kind::String_,
            'bool' => $kind === Kind::True_ || $kind === Kind::False_,
            'true' => $kind === Kind::True_,
            'false' => $kind === Kind::False_,
            'null' => $kind === Kind::Null_,
            'array' => $kind === Kind::Array_,
            'object' => $kind === Kind::Object_,
            'iterable' => $kind === Kind::Array_,
            'void', 'never', 'callable' => false,
            default => null,
        };
    }
}
