<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\Visibility;

/**
 * Canonical declared storage and its conservative write constraints.
 *
 * Preconditions: declaration belongs to a compiler-valid closed hierarchy.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\PropertyNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\ResolvedProperty;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $property = (new PhpParser())->parse('<?php class Order { public int $total; }')
 *     ->ast?->children()[0]->children()[0];
 * assert($property instanceof PropertyNode);
 *
 * $resolved = new ResolvedProperty('order', $property, readonlyClass: false);
 *
 * assert($resolved->allowsWrite(AbstractType::of(AbstractTypeKind::Integer)));
 * assert(!$resolved->allowsWrite(AbstractType::of(AbstractTypeKind::String_)));
 * assert(!$resolved->allowsReference());   // the property is typed
 * ```
 *
 * References: PHP typed properties, asymmetric visibility and readonly rules.
 *
 * @experimental
 */
final readonly class ResolvedProperty
{
    public function __construct(
        public string $owner,
        private PropertyNode $declaration,
        private bool $readonlyClass,
        private ?NominalTypeResolver $nominal = null,
        private ?bool $writeAccessible = null,
    ) {}

    public function allowsReference(): bool
    {
        return $this->writable() && $this->declaration->type() === null;
    }

    public function allowsWrite(AbstractType $value): bool
    {
        if (!$this->writable() || $value->isBottom() || $value->contains(Kind::Array_)) {
            return false;
        }

        $type = $this->declaration->type();

        if ($type === null) {
            return true;
        }

        if ($this->nominal !== null && $type instanceof TypeNode) {
            return $this->nominal->accepts($type, $value);
        }

        $constraint = $type instanceof TypeNode ? self::scalarConstraint($type) : null;

        return $constraint !== null && $value->isSubtypeOf($constraint);
    }

    private function writable(): bool
    {
        $visibility = $this->declaration->writeVisibility() ?? $this->declaration->visibility();
        $accessible = $this->writeAccessible ?? $visibility === Visibility::Public;

        return $accessible && !$this->readonlyClass && !$this->declaration->isReadonly();
    }

    private static function scalarConstraint(TypeNode $type): ?AbstractType
    {
        if ($type->isUnion() || $type->isIntersection()) {
            return null;
        }

        $constraint = match (strtolower($type->name())) {
            'int' => AbstractType::of(Kind::Integer),
            'float' => AbstractType::of(Kind::Float_),
            'string' => AbstractType::of(Kind::String_),
            'bool' => AbstractType::of(Kind::True_, Kind::False_),
            'true' => AbstractType::of(Kind::True_),
            'false' => AbstractType::of(Kind::False_),
            'null' => AbstractType::of(Kind::Null_),
            default => null,
        };

        if ($constraint === null || !$type->isNullable()) {
            return $constraint;
        }

        return $constraint->join(AbstractType::of(Kind::Null_));
    }
}
