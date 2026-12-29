<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Enum\AllocationMultiplicity;
use KaririCode\Parser\Enum\HeapRegionKind;

/**
 * Immutable local points-to facts and allocation-history upper bounds.
 *
 * Preconditions: all sites are fresh at entry and allocation events recorded;
 * caller supplies sound local alias relations and excludes unmodelled effects.
 * Thread-safety: immutable.
 * Side effects: none; saturation discards facts permanently.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Core\Semantic\PointsToState;
 * use KaririCode\Parser\Enum\AllocationMultiplicity;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $region = new HeapRegion(HeapRegionKind::Object_, 'checkout.php:12');
 *
 * $once = PointsToState::empty()->allocate('$order', $region);
 * assert($once->uniqueObjectRegion('$order') === $region);
 *
 * $twice = $once->allocate('$other', $region);   // the same site again, as in a loop
 *
 * assert($twice->multiplicity($region) === AllocationMultiplicity::Many);
 * assert($twice->uniqueObjectRegion('$order') === null);
 * ```
 *
 * References: flow-sensitive points-to and allocation cardinality analysis.
 *
 * @experimental
 */
final readonly class PointsToState
{
    private const int MAX_ENTRIES = 1024;

    /**
     * @param array<string, PointsToSet> $bindings
     * @param array<string, AllocationMultiplicity> $allocations
     */
    private function __construct(
        private array $bindings,
        private array $allocations,
        public bool $isSaturated = false,
    ) {}

    public static function empty(): self
    {
        return new self([], []);
    }

    public function invalidate(): self
    {
        return $this->isSaturated ? $this : new self(bindings: [], allocations: [], isSaturated: true);
    }

    public function pointsTo(string $variable): PointsToSet
    {
        return $this->bindings[$variable] ?? PointsToSet::unknown();
    }

    public function multiplicity(HeapRegion $region): AllocationMultiplicity
    {
        return $this->isSaturated
            ? AllocationMultiplicity::Many
            : ($this->allocations[$region->key()] ?? AllocationMultiplicity::None);
    }

    public function assign(string $variable, PointsToSet $value, ?LocalAliasRelations $aliases = null): self
    {
        if ($this->isSaturated) {
            return $this;
        }

        $aliases ??= LocalAliasRelations::empty();
        $definite = array_fill_keys($aliases->definiteWriteTargets($variable), true);
        $bindings = $this->bindings;

        foreach ($aliases->affectedByWrite($variable) as $target) {
            $updated = isset($definite[$target]) ? $value : $this->pointsTo($target)->join($value);
            self::store(bindings: $bindings, variable: $target, value: $updated);
        }

        return self::bounded($bindings, $this->allocations);
    }

    public function allocate(string $variable, HeapRegion $region, ?LocalAliasRelations $aliases = null): self
    {
        if ($this->isSaturated) {
            return $this;
        }

        $allocations = $this->allocations;
        $allocations[$region->key()] = $this->multiplicity($region)->increment();
        $state = self::bounded($this->bindings, $allocations);

        return $state->assign(variable: $variable, value: PointsToSet::region($region), aliases: $aliases);
    }

    /**
     * Candidate for a singleton object receiver, not proof of safe property
     * writes. Array storage, escapes, magic methods and field aliases need
     * independent checks.
     */
    public function uniqueObjectRegion(string $variable): ?HeapRegion
    {
        $region = $this->pointsTo($variable)->singletonRegion();

        if ($region === null || $region->kind !== HeapRegionKind::Object_) {
            return null;
        }

        return $this->multiplicity($region) === AllocationMultiplicity::AtMostOne ? $region : null;
    }

    public function join(self $other): self
    {
        if ($this->isSaturated || $other->isSaturated) {
            return $this->invalidate();
        }

        $bindings = [];

        foreach (array_intersect_key($this->bindings, $other->bindings) as $name => $value) {
            self::store(bindings: $bindings, variable: $name, value: $value->join($other->bindings[$name]));
        }

        $allocations = $this->allocations;

        foreach ($other->allocations as $key => $count) {
            $allocations[$key] = ($allocations[$key] ?? AllocationMultiplicity::None)->join($count);
        }

        return self::bounded($bindings, $allocations);
    }

    public function equivalent(self $other): bool
    {
        if ($this->isSaturated !== $other->isSaturated || count($this->bindings) !== count($other->bindings)) {
            return false;
        }

        if (!self::sameAllocations($this->allocations, $other->allocations)) {
            return false;
        }

        foreach ($this->bindings as $name => $value) {
            if (!$value->equivalent($other->pointsTo($name))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, AllocationMultiplicity> $left
     * @param array<string, AllocationMultiplicity> $right
     */
    private static function sameAllocations(array $left, array $right): bool
    {
        if (count($left) !== count($right)) {
            return false;
        }

        foreach ($left as $key => $count) {
            if (($right[$key] ?? null) !== $count) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, PointsToSet> $bindings
     * @param array<string, AllocationMultiplicity> $allocations
     */
    private static function bounded(array $bindings, array $allocations): self
    {
        return count($bindings) > self::MAX_ENTRIES || count($allocations) > self::MAX_ENTRIES
            ? self::empty()->invalidate() : new self($bindings, $allocations);
    }

    /** @param array<string, PointsToSet> $bindings */
    private static function store(array &$bindings, string $variable, PointsToSet $value): void
    {
        if ($value->isUnknown) {
            unset($bindings[$variable]);
        } else {
            $bindings[$variable] = $value;
        }
    }
}
