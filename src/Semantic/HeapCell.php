<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

/**
 * Immutable pair of value-type and points-to facts for one memory cell.
 *
 * Preconditions: both components overapproximate the same runtime value.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: HeapCell::unknown().
 * References: product abstract domains.
 */
final readonly class HeapCell
{
    public function __construct(public AbstractType $type, public PointsToSet $points) {}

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
        return new self($this->type->join($other->type), $this->points->join($other->points));
    }

    public function equivalent(self $other): bool
    {
        return $this->type->equivalent($other->type) && $this->points->equivalent($other->points);
    }
}
