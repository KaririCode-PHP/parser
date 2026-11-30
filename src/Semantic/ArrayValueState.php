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
        private NestedArrayBacking $nestedBacking,
        public bool $isSaturated = false,
    ) {}

    public static function empty(): self
    {
        return new self(arrays: [], pendingCopies: LocalAliasRelations::empty(), nestedBacking: NestedArrayBacking::empty());
    }

    public function invalidate(): self
    {
        return $this->isSaturated ? $this : new self(arrays: [], pendingCopies: LocalAliasRelations::empty(), nestedBacking: NestedArrayBacking::empty(), isSaturated: true);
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

        return count($arrays) > self::MAX_ARRAYS ? $this->invalidate() : new self(arrays: $arrays, pendingCopies: $this->pendingCopies, nestedBacking: $this->nestedBacking);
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
        return $this->pendingCopies->pairCount() !== 0 || $this->nestedBacking->pairCount() !== 0;
    }

    public function mayShareBacking(string $left, string $right): bool
    {
        return $this->isSaturated || $this->pendingCopies->mayAlias($left, $right) || $this->nestedBacking->mayShare($left, $right)
            || $this->sharesExtractedBacking($left, $right);
    }

    /** Whether a logical owner may still share physical array backing. */
    public function hasPendingBacking(string $owner): bool
    {
        return $this->isSaturated || count($this->pendingCopies->affectedByWrite($owner)) > 1 || $this->nestedBacking->hasOwner($owner)
            || $this->hasCrossPathBacking($owner);
    }

    public function hasCrossPathBacking(string $owner): bool
    {
        $snapshot = $this->valueOf($owner);

        if ($snapshot === null) {
            return false;
        }

        foreach ($snapshot->referencePaths() as $path) {
            if ($this->nestedBacking->hasExtractionBacking($owner, $path)) {
                return true;
            }
        }

        return false;
    }

    private function sharesExtractedBacking(string $left, string $right): bool
    {
        $leftPaths = $this->valueOf($left)?->referencePaths() ?? [];
        $rightPaths = $this->valueOf($right)?->referencePaths() ?? [];

        foreach ($leftPaths as $leftPath) {
            foreach ($rightPaths as $rightPath) {
                if ($this->nestedBacking->mayShareExtraction(left: $left, leftLeaf: $leftPath, right: $right, rightLeaf: $rightPath)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<string, string> $pairs */
    public function shareExtraction(array $pairs): self
    {
        return $this->isSaturated ? $this : self::bounded(
            arrays: $this->arrays,
            copies: $this->pendingCopies,
            nested: $this->nestedBacking->shareExtraction($pairs),
        );
    }

    /** Caller proves target and source are independent logical array owners. */
    public function markSharedCopy(string $target, string $source): self
    {
        if ($this->isSaturated) {
            return $this;
        }

        return self::bounded(arrays: $this->arrays, copies: $this->pendingCopies->bind($target, $source), nested: $this->nestedBacking);
    }

    /** @param array<string, non-empty-list<int|string>> $paths */
    public function markNestedCopy(string $target, string $source, array $paths): self
    {
        return $this->isSaturated ? $this : self::bounded(
            arrays: $this->arrays,
            copies: $this->pendingCopies,
            nested: $this->nestedBacking->share(target: $target, source: $source, paths: $paths),
        );
    }

    /** @param non-empty-list<int|string> $path */
    public function separateNestedPath(string $owner, array $path): self
    {
        return $this->isSaturated ? $this : new self(
            arrays: $this->arrays,
            pendingCopies: $this->pendingCopies->detach($owner),
            nestedBacking: $this->nestedBacking->separate($owner, $path),
        );
    }

    /**
     * A reference can be registered only when its own parent has no
     * tracked deferred backing. Other parents remain independently guarded.
     * @param non-empty-list<int|string> $path
     */
    public function hasPendingPath(string $owner, array $path): bool
    {
        if ($this->isSaturated || $this->nestedBacking->hasExtractionBacking($owner, $path)) {
            return true;
        }

        return count($path) === 1
            ? count($this->pendingCopies->affectedByWrite($owner)) > 1
            : $this->nestedBacking->hasPendingLeaf($owner, $path);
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

    /** A direct offset write forces separation of this owner's backing. */
    public function separate(string $owner): self
    {
        return $this->isSaturated
            ? $this : new self(arrays: $this->arrays, pendingCopies: $this->pendingCopies->detach($owner), nestedBacking: $this->nestedBacking);
    }

    /** @param array<string, ArraySnapshot> $arrays */
    private static function bounded(array $arrays, LocalAliasRelations $copies, NestedArrayBacking $nested): self
    {
        return $copies->pairCount() + $nested->pairCount() > self::MAX_COPY_PAIRS
            ? self::empty()->invalidate() : new self(arrays: $arrays, pendingCopies: $copies, nestedBacking: $nested);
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

        return self::bounded(
            arrays: $arrays,
            copies: $this->pendingCopies->join($other->pendingCopies),
            nested: $this->nestedBacking->join($other->nestedBacking),
        );
    }

    public function equivalent(self $other): bool
    {
        if ($this->isSaturated !== $other->isSaturated || !$this->pendingCopies->equivalent($other->pendingCopies)
            || !$this->nestedBacking->equivalent($other->nestedBacking) || count($this->arrays) !== count($other->arrays)) {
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
