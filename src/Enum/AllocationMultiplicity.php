<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * Upper bound on cumulative allocations at one site on a concrete path.
 *
 * Preconditions: every allocation event is recorded.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: AllocationMultiplicity::None->increment().
 * References: allocation-site abstraction and cardinality analysis.
 *
 * @experimental
 */
enum AllocationMultiplicity
{
    case None;
    case AtMostOne;
    case Many;

    public function increment(): self
    {
        return $this === self::None ? self::AtMostOne : self::Many;
    }

    public function join(self $other): self
    {
        if ($this === self::Many || $other === self::Many) {
            return self::Many;
        }

        return $this === self::AtMostOne || $other === self::AtMostOne
            ? self::AtMostOne : self::None;
    }
}
