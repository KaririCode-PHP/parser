<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * Distinguishes object allocations and abstract array storage.
 *
 * Preconditions: none.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $object = new HeapRegion(HeapRegionKind::Object_, 'checkout.php:12');
 * $array  = new HeapRegion(HeapRegionKind::Array_, 'checkout.php:12');
 *
 * assert(!$object->equivalent($array));   // the same site, two kinds of storage
 * ```
 *
 * References: allocation-site heap abstraction.
 *
 * @experimental
 */
enum HeapRegionKind
{
    case Object_;
    case Array_;
}
