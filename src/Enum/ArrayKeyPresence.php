<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * Presence of an exact key in a bounded closed array shape.
 *
 * Preconditions: a known array snapshot; missing snapshots are unknown.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\ArraySnapshot;
 * use KaririCode\Parser\Core\Semantic\HeapCell;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 * use KaririCode\Parser\Enum\ArrayKeyPresence;
 *
 * $cell = new HeapCell(AbstractType::of(AbstractTypeKind::Integer), PointsToSet::nonHeap());
 * $items = ArraySnapshot::empty()->write('qty', $cell);
 * assert($items !== null);
 *
 * assert($items->presence('qty') === ArrayKeyPresence::Required);
 * assert($items->presence('coupon') === ArrayKeyPresence::Absent);
 * ```
 *
 * References: abstract interpretation and PHP array shape analysis.
 *
 * @experimental
 */
enum ArrayKeyPresence
{
    case Required;
    case Optional;
    case Absent;
}
