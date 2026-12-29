<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Enum\HeapRegionKind;

/**
 * Exact field selector within an abstract allocation region.
 *
 * Preconditions: callers resolve canonical property slots, including declaring
 * class for private properties, and normalize dynamic selectors before use.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Core\Semantic\MemoryLocation;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $object = new HeapRegion(HeapRegionKind::Object_, 'checkout.php:12');
 * $total  = MemoryLocation::property($object, 'total');
 *
 * assert($total->equivalent(MemoryLocation::property($object, 'total')));
 * assert(!$total->equivalent(MemoryLocation::property($object, 'total', 'App\Order')));
 *
 * $items = new HeapRegion(HeapRegionKind::Array_, 'checkout.php:13');
 * assert(MemoryLocation::element($items, '1')->equivalent(MemoryLocation::element($items, 1)));
 * ```
 *
 * References: field-sensitive heap abstraction.
 *
 * @experimental
 */
final readonly class MemoryLocation
{
    private function __construct(public HeapRegion $region, private string $selector) {}

    public static function property(HeapRegion $region, string $name, ?string $declaringClass = null): self
    {
        if ($region->kind !== HeapRegionKind::Object_) {
            throw new \InvalidArgumentException('Property locations require an object region');
        }

        $owner = strtolower(ltrim($declaringClass ?? '', '\\'));

        if ($declaringClass !== null && $owner === '') {
            throw new \InvalidArgumentException('Declaring class must not be empty');
        }

        return new self($region, 'p:' . strlen($owner) . ':' . $owner . ':' . $name);
    }

    public static function element(HeapRegion $region, int|string $key): self
    {
        if ($region->kind !== HeapRegionKind::Array_) {
            throw new \InvalidArgumentException('Element locations require an array region');
        }

        // Native PHP array keys normalize decimal strings when representable
        // as integers. The analysis targets the executing platform's int size.
        $normalized = array_key_first([$key => true]);
        $prefix = is_int($normalized) ? 'i:' : 's:';

        return new self($region, $prefix . $normalized);
    }

    public function key(): string
    {
        return $this->region->key() . ':' . $this->selector;
    }

    public function equivalent(self $other): bool
    {
        return $this->region->equivalent($other->region) && $this->selector === $other->selector;
    }
}
