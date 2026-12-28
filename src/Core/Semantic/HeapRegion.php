<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Enum\HeapRegionKind;

/**
 * Abstract allocation region, not a concrete runtime object identity.
 *
 * Preconditions: site is a stable identifier including source and context;
 * identical site and kind denote the same region in one analysis.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $region = new HeapRegion(HeapRegionKind::Object_, 'checkout.php:42');
 *
 * assert($region->key() === 'Object_:15:checkout.php:42');
 * assert(!$region->equivalent(new HeapRegion(HeapRegionKind::Array_, 'checkout.php:42')));
 * ```
 *
 * References: allocation-site heap abstraction.
 *
 * @experimental
 */
final readonly class HeapRegion
{
    public function __construct(public HeapRegionKind $kind, public string $site)
    {
        if ($site === '') {
            throw new \InvalidArgumentException('Heap region requires a nonempty allocation identifier');
        }
    }

    public function key(): string
    {
        return $this->kind->name . ':' . strlen($this->site) . ':' . $this->site;
    }

    public function equivalent(self $other): bool
    {
        return $this->kind === $other->kind && $this->site === $other->site;
    }
}
