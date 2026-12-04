<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

/**
 * Carries the byte range an editor changed, as start and end offsets into
 * the source.
 *
 * Preconditions: 0 <= startOffset <= endOffset <= the source length; not
 * validated.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $region = new ChangeRegion(startOffset: 120, endOffset: 124);
 *
 * References: ADR-008. ARFA 1.3 P3: work proportional to the edit.
 *
 * @api
 */
final readonly class ChangeRegion
{
    public function __construct(
        public int $startOffset,
        public int $endOffset,
    ) {}
}
