<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

/**
 * Bounded map of independently assignable local array values.
 *
 * Preconditions: callers supply sound local alias relations for aliased writes;
 * absent snapshots are unknown, not empty arrays. Copies retain object identity.
 * Thread-safety: immutable.
 * Side effects: none; saturation permanently discards array facts.
 * Example: ArrayValueState::empty()->assign('$a', ArraySnapshot::empty()).
 * References: flow-sensitive copy-on-write abstract value semantics.
 */
final readonly class ArrayValueState
{
    private const int MAX_ARRAYS = 128;
    private const int MAX_COPY_PAIRS = 1024;

    /** @param array<string, ArraySnapshot> $arrays */
    private function __construct(
        private array $arrays,
        private LocalAliasRelations $pendingCopies,
        public bool $isSaturated = false,
    ) {}

    public static function empty(): self
    {
        return new self([], LocalAliasRelations::empty());
    }

    public function invalidate(): self
    {
        return $this->isSaturated ? $this : new self(arrays: [], pendingCopies: LocalAliasRelations::empty(), isSaturated: true);
    }

    public function valueOf(string $name): ?ArraySnapshot
    {
        return $this->arrays[$name] ?? null;
    }

    public function assign(string $name, ?ArraySnapshot $value): self
    {
        if ($this->isSaturated) {
            return $this;
        }

        $arrays = $this->arrays;

        if ($value === null) {
            unset($arrays[$name]);
        } else {
            $arrays[$name] = $value;
        }

        return count($arrays) > self::MAX_ARRAYS ? $this->invalidate() : new self($arrays, $this->pendingCopies);
    }

    /** Propagates a value write, not reference rebinding, across local aliases. */
    public function assignAliased(string $name, ?ArraySnapshot $value, LocalAliasRelations $aliases): self
    {
        if ($this->isSaturated) {
            return $this;
        }

        $definite = array_fill_keys($aliases->definiteWriteTargets($name), true);
        $state = $this;

        foreach ($aliases->affectedByWrite($name) as $target) {
            $updated = isset($definite[$target]) ? $value : $this->weakValue($target, $value);
            $state = $state->assign($target, $updated);
        }

        return $state;
    }

    private function weakValue(string $name, ?ArraySnapshot $value): ?ArraySnapshot
    {
        $old = $this->valueOf($name);

        return $old === null || $value === null ? null : $old->join($value);
    }

    /** @return array<string, array<int|string, string>> */
    public function referenceLayouts(): array
    {
        $layouts = [];

        foreach ($this->arrays as $name => $array) {
            if ($array->referenceSlots() !== []) {
                $layouts[$name] = $array->referenceSlots();
            }
        }

        ksort($layouts, SORT_STRING);

        return $layouts;
    }

    /** Possible deferred physical sharing, distinct from reference-cell aliases. */
    public function hasSharedCopies(): bool
    {
        return $this->pendingCopies->pairCount() !== 0;
    }

    public function mayShareBacking(string $left, string $right): bool
    {
        return $this->isSaturated || $this->pendingCopies->mayAlias($left, $right);
    }

    /** Whether a logical owner may still share physical array backing. */
    public function hasPendingBacking(string $owner): bool
    {
        return $this->isSaturated || count($this->pendingCopies->affectedByWrite($owner)) > 1;
    }

    /** Caller proves target and source are independent logical array owners. */
    public function markSharedCopy(string $target, string $source): self
    {
        if ($this->isSaturated) {
            return $this;
        }

        return self::bounded($this->arrays, $this->pendingCopies->bind($target, $source));
    }

    /** A direct offset write forces separation of this owner's backing. */
    public function separate(string $owner): self
    {
        return $this->isSaturated
            ? $this : new self($this->arrays, $this->pendingCopies->detach($owner));
    }

    /** @param array<string, ArraySnapshot> $arrays */
    private static function bounded(array $arrays, LocalAliasRelations $copies): self
    {
        return $copies->pairCount() > self::MAX_COPY_PAIRS
            ? self::empty()->invalidate() : new self($arrays, $copies);
    }

    public function join(self $other): self
    {
        if ($this->isSaturated || $other->isSaturated) {
            return $this->invalidate();
        }

        $arrays = [];

        foreach (array_intersect_key($this->arrays, $other->arrays) as $name => $value) {
            $joined = $value->join($other->arrays[$name]);

            if ($joined !== null) {
                $arrays[$name] = $joined;
            }
        }

        return self::bounded($arrays, $this->pendingCopies->join($other->pendingCopies));
    }

    public function equivalent(self $other): bool
    {
        if ($this->isSaturated !== $other->isSaturated || !$this->pendingCopies->equivalent($other->pendingCopies)
            || count($this->arrays) !== count($other->arrays)) {
            return false;
        }

        foreach ($this->arrays as $name => $value) {
            $candidate = $other->arrays[$name] ?? null;

            if ($candidate === null || !$value->equivalent($candidate)) {
                return false;
            }
        }

        return true;
    }
}
