<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;

/**
 * Immutable pair of value-type and points-to facts for one memory cell.
 *
 * Preconditions: both components overapproximate the same runtime value.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\HeapCell;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $count = new HeapCell(AbstractType::of(AbstractTypeKind::Integer), PointsToSet::nonHeap());
 * $label = new HeapCell(AbstractType::of(AbstractTypeKind::String_), PointsToSet::nonHeap());
 *
 * $either = $count->join($label);
 *
 * assert($either->type->contains(AbstractTypeKind::String_) && !$either->isUnknown());
 * assert(!$either->equivalent($count));
 * assert(HeapCell::unknown()->isUnknown());
 * ```
 *
 * References: product abstract domains.
 *
 * @experimental
 */
final readonly class HeapCell
{
    public function __construct(
        public AbstractType $type,
        public PointsToSet $points,
        public ?ArraySnapshot $array = null,
    ) {}

    public static function forArray(ArraySnapshot $array): self
    {
        return new self(type: AbstractType::of(Kind::Array_), points: PointsToSet::unknown(), array: $array);
    }

    public static function unknown(): self
    {
        return new self(AbstractType::unknown(), PointsToSet::unknown());
    }

    public function isUnknown(): bool
    {
        return $this->type->isUnknown() && $this->points->isUnknown;
    }

    public function join(self $other): self
    {
        $array = $this->array !== null && $other->array !== null ? $this->array->join($other->array) : null;

        return new self(type: $this->type->join($other->type), points: $this->points->join($other->points), array: $array);
    }

    public function equivalent(self $other): bool
    {
        if ($this === $other) {
            return true;
        }

        return $this->type->equivalent($other->type) && $this->points->equivalent($other->points)
            && $this->equivalentArray($other);
    }

    private function equivalentArray(self $other): bool
    {
        if ($this->array === null || $other->array === null) {
            return $this->array === $other->array;
        }

        return $this->array->equivalent($other->array);
    }
}
