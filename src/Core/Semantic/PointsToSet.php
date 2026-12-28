<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Bounded set of possible heap regions and a possible non-heap value.
 *
 * Preconditions: region identifiers are canonical within the analysis.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $region = new HeapRegion(HeapRegionKind::Object_, 'checkout.php:12');
 * $one = PointsToSet::region($region);
 *
 * assert($one->singletonRegion() === $region);
 *
 * $maybe = $one->join(PointsToSet::nonHeap());   // an object, or something like null
 *
 * assert($maybe->mayBeNonHeap && $maybe->singletonRegion() === null);
 * assert($maybe->regions() === [$region]);
 * ```
 *
 * References: finite powerset points-to domains.
 *
 * @experimental
 */
final readonly class PointsToSet
{
    private const int MAX_TARGETS = 32;

    /** @param array<string, HeapRegion> $targets */
    private function __construct(
        private array $targets,
        public bool $mayBeNonHeap,
        public bool $isUnknown = false,
    ) {}

    public static function unknown(): self
    {
        return new self(targets: [], mayBeNonHeap: true, isUnknown: true);
    }

    public static function nonHeap(): self
    {
        return new self([], true);
    }

    public static function region(HeapRegion $region): self
    {
        return new self([$region->key() => $region], false);
    }

    /** @return list<HeapRegion> Known possibilities; unknown is not an empty set. */
    public function regions(): array
    {
        return array_values($this->targets);
    }

    public function singletonRegion(): ?HeapRegion
    {
        if ($this->isUnknown || $this->mayBeNonHeap || count($this->targets) !== 1) {
            return null;
        }

        return $this->targets[array_key_first($this->targets)];
    }

    public function join(self $other): self
    {
        if ($this->isUnknown || $other->isUnknown) {
            return self::unknown();
        }

        $targets = $this->targets + $other->targets;

        if (count($targets) > self::MAX_TARGETS) {
            return self::unknown();
        }

        ksort($targets, SORT_STRING);

        return new self($targets, $this->mayBeNonHeap || $other->mayBeNonHeap);
    }

    public function equivalent(self $other): bool
    {
        return $this->isUnknown === $other->isUnknown
            && $this->mayBeNonHeap === $other->mayBeNonHeap
            && array_keys($this->targets) === array_keys($other->targets);
    }
}
