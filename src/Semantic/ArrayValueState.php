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

    /** @param array<string, ArraySnapshot> $arrays */
    private function __construct(
        private array $arrays,
        public bool $isSaturated = false,
        public bool $hasSharedCopies = false,
    ) {}

    public static function empty(): self
    {
        return new self([]);
    }

    public function invalidate(): self
    {
        return $this->isSaturated ? $this : new self([], true);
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

        return count($arrays) > self::MAX_ARRAYS ? $this->invalidate() : new self(arrays: $arrays, hasSharedCopies: $this->hasSharedCopies);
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

    public function markSharedCopy(): self
    {
        return $this->isSaturated || $this->hasSharedCopies
            ? $this : new self(arrays: $this->arrays, hasSharedCopies: true);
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

        return new self(arrays: $arrays, hasSharedCopies: $this->hasSharedCopies || $other->hasSharedCopies);
    }

    public function equivalent(self $other): bool
    {
        if ($this->isSaturated !== $other->isSaturated || $this->hasSharedCopies !== $other->hasSharedCopies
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
