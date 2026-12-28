<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Bounded map of independently assignable local array values.
 *
 * Preconditions: callers supply sound local alias relations for aliased writes;
 * absent snapshots are unknown, not empty arrays. Copies retain object identity.
 * Thread-safety: immutable.
 * Side effects: none; saturation permanently discards array facts.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\ArraySnapshot;
 * use KaririCode\Parser\Core\Semantic\ArrayValueState;
 *
 * $state = ArrayValueState::empty()->assign('$order', ArraySnapshot::empty());
 *
 * assert($state->valueOf('$order') !== null);
 * assert($state->valueOf('$invoice') === null);
 * assert($state->invalidate()->valueOf('$order') === null);
 * ```
 *
 * References: flow-sensitive copy-on-write abstract value semantics.
 *
 * @experimental
 */
final readonly class ArrayValueState
{
    private const int MAX_ARRAYS = 128;
    private const int MAX_COPY_PAIRS = 1024;

    /** @param array<string, ArraySnapshot> $arrays */
    private function __construct(
        private array $arrays,
        private NestedArrayBacking $backing,
        public bool $isSaturated = false,
    ) {}

    public static function empty(): self
    {
        return new self(arrays: [], backing: NestedArrayBacking::empty());
    }

    public function invalidate(): self
    {
        return $this->isSaturated ? $this : new self(arrays: [], backing: NestedArrayBacking::empty(), isSaturated: true);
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

        return count($arrays) > self::MAX_ARRAYS ? $this->invalidate() : new self(arrays: $arrays, backing: $this->backing);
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

    /** @return array<string, array<string, string>> */
    public function referenceLayouts(): array
    {
        $layouts = [];

        foreach ($this->arrays as $name => $array) {
            if ($array->hasReferences()) {
                $layouts[$name] = $array->referenceLayout();
            }
        }

        ksort($layouts, SORT_STRING);

        return $layouts;
    }

    /** Possible deferred physical sharing, distinct from reference-cell aliases. */
    public function hasSharedCopies(): bool
    {
        return $this->backing->pairCount() !== 0;
    }

    public function mayShareBacking(string $left, string $right): bool
    {
        return $this->isSaturated || $this->backing->mayShareParents($this->parentIdentities($left), $this->parentIdentities($right));
    }

    /** @return list<string> */
    private function parentIdentities(string $owner): array
    {
        $identities = [ReferenceSlot::arrayBackingName($owner, [])];
        $paths = $this->valueOf($owner)?->referencePaths() ?? [];

        foreach ($paths as $path) {
            $parent = array_slice(array: $path, offset: 0, length: -1);
            $identities[] = ReferenceSlot::arrayBackingName($owner, $parent);
        }

        return array_values(array_unique($identities));
    }

    /** Whether a logical owner may still share physical array backing. */
    public function hasPendingBacking(string $owner): bool
    {
        return $this->isSaturated || $this->backing->hasPendingRoot($owner) || $this->pendingReferenceSlots($owner) !== [];
    }

    /** @param array<string, string> $pairs */
    public function shareExtraction(array $pairs): self
    {
        return $this->isSaturated ? $this : self::bounded($this->arrays, $this->backing->sharePairs($pairs));
    }

    /** Caller proves target and source are independent logical array owners. */
    public function markSharedCopy(string $target, string $source): self
    {
        return $this->shareExtraction([
            ReferenceSlot::arrayBackingName($target, []) => ReferenceSlot::arrayBackingName($source, []),
        ]);
    }

    /** @param array<string, non-empty-list<int|string>> $paths */
    public function markNestedCopy(string $target, string $source, array $paths): self
    {
        return $this->isSaturated ? $this : self::bounded(
            $this->arrays,
            $this->backing->share(target: $target, source: $source, paths: $paths),
        );
    }

    /** @param non-empty-list<int|string> $path */
    public function separateNestedPath(string $owner, array $path): self
    {
        return $this->isSaturated ? $this : new self($this->arrays, $this->backing->separate($owner, $path));
    }

    /** @param non-empty-list<int|string> $path */
    public function hasPendingPath(string $owner, array $path): bool
    {
        return $this->isSaturated || $this->backing->hasPendingLeaf($owner, $path);
    }

    /** @return list<string> */
    public function pendingReferenceSlots(string $owner): array
    {
        $snapshot = $this->valueOf($owner);

        if ($snapshot === null) {
            return [];
        }

        $slots = [];

        foreach ($snapshot->referencePaths() as $slot => $path) {
            if ($this->hasPendingPath($owner, $path)) {
                $slots[] = $slot;
            }
        }

        return $slots;
    }

    /** A direct offset write forces separation of this owner's root backing. */
    public function separate(string $owner): self
    {
        return $this->separateNestedPath($owner, [0]);
    }

    /** @param array<string, ArraySnapshot> $arrays */
    private static function bounded(array $arrays, NestedArrayBacking $backing): self
    {
        return $backing->pairCount() > self::MAX_COPY_PAIRS
            ? self::empty()->invalidate() : new self($arrays, $backing);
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

        return self::bounded($arrays, $this->backing->join($other->backing));
    }

    public function equivalent(self $other): bool
    {
        if ($this->isSaturated !== $other->isSaturated || !$this->backing->equivalent($other->backing)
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
