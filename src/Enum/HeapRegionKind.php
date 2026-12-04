<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * Distinguishes object allocations and abstract array storage.
 *
 * Preconditions: none.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: HeapRegionKind::Object_.
 * References: allocation-site heap abstraction.
 *
 * @experimental
 */
enum HeapRegionKind
{
    case Object_;
    case Array_;
}
