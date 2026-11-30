<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * Presence of an exact key in a bounded closed array shape.
 *
 * Preconditions: a known array snapshot; missing snapshots are unknown.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: ArrayKeyPresence::Optional after a conditional insertion.
 * References: abstract interpretation and PHP array shape analysis.
 */
enum ArrayKeyPresence
{
    case Required;
    case Optional;
    case Absent;
}
