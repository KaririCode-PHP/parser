<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Bounded may-escape graph over abstract heap regions.
 *
 * Preconditions: regions are initially local; all external exposures and
 * possible containment edges are supplied by the caller. Unknown targets
 * conservatively saturate the graph. Edges and exposure are never retracted.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\EscapeState;
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $order = new HeapRegion(HeapRegionKind::Object_, 'new Order');
 * $draft = new HeapRegion(HeapRegionKind::Object_, 'new Draft');
 *
 * $state = EscapeState::empty()->expose(PointsToSet::region($order));
 * assert($state->mayEscape($order) && !$state->mayEscape($draft));
 * ```
 *
 * References: connection-graph escape analysis and finite may domains.
 *
 * @experimental
 */
final readonly class EscapeState
{
    private const int MAX_ROOTS = 1024;
    private const int MAX_EDGES = 1024;

    /**
     * @param array<string, HeapRegion> $roots
     * @param array<string, array<string, HeapRegion>> $links
     */
    private function __construct(
        private array $roots,
        private array $links,
        public bool $isSaturated = false,
    ) {}

    public static function empty(): self
    {
        return new self([], []);
    }

    public function invalidate(): self
    {
        return $this->isSaturated ? $this : new self(roots: [], links: [], isSaturated: true);
    }

    /** Records a possible return, publication or exposure to an external effect. */
    public function expose(PointsToSet $value): self
    {
        if ($this->isSaturated || $value->isUnknown) {
            return $this->invalidate();
        }

        $roots = $this->roots;

        foreach ($value->regions() as $region) {
            $roots[$region->key()] = $region;
        }

        return self::bounded($roots, $this->links);
    }

    /** Records that an owner may contain a reference to a target region. */
    public function link(PointsToSet $owners, PointsToSet $values): self
    {
        if ($this->isSaturated || $owners->isUnknown || $values->isUnknown) {
            return $this->invalidate();
        }

        $targets = [];

        foreach ($values->regions() as $region) {
            $targets[$region->key()] = $region;
        }

        if ($targets === []) {
            return $this;
        }

        $links = $this->links;

        foreach ($owners->regions() as $owner) {
            $key = $owner->key();
            $links[$key] = ($links[$key] ?? []) + $targets;
        }

        return self::bounded($this->roots, $links);
    }

    /** @return list<HeapRegion>|null Null denotes unknown/all possible escapes. */
    public function escapedRegions(): ?array
    {
        if ($this->isSaturated) {
            return null;
        }

        $visited = $this->roots;
        $pending = array_values($visited);

        while (($region = array_pop($pending)) !== null) {
            foreach ($this->links[$region->key()] ?? [] as $key => $target) {
                if (!isset($visited[$key])) {
                    $visited[$key] = $target;
                    $pending[] = $target;
                }
            }
        }

        ksort($visited, SORT_STRING);

        return array_values($visited);
    }

    public function mayEscape(HeapRegion $region): bool
    {
        if ($this->isSaturated) {
            return true;
        }

        $target = $region->key();

        if (isset($this->roots[$target])) {
            return true;
        }

        if ($this->roots === [] || $this->links === []) {
            return false;
        }

        $visited = $this->roots;
        $pending = \array_keys($visited);

        while (($key = \array_pop($pending)) !== null) {
            foreach ($this->links[$key] ?? [] as $nextKey => $nextRegion) {
                if ($nextKey === $target) {
                    return true;
                }

                if (!isset($visited[$nextKey])) {
                    $visited[$nextKey] = $nextRegion;
                    $pending[]         = $nextKey;
                }
            }
        }

        return false;
    }

    /** Drops facts reachable from exposed roots before unknown external writes. */
    public function invalidateEscapedHeap(AbstractHeap $heap): AbstractHeap
    {
        $escaped = $this->escapedRegions();

        if ($escaped === null) {
            return $heap->invalidate();
        }

        foreach ($escaped as $region) {
            $heap = $heap->forgetRegion($region);
        }

        return $heap;
    }

    public function join(self $other): self
    {
        if ($this->isSaturated || $other->isSaturated) {
            return $this->invalidate();
        }

        $links = $this->links;

        foreach ($other->links as $key => $targets) {
            $links[$key] = ($links[$key] ?? []) + $targets;
        }

        return self::bounded($this->roots + $other->roots, $links);
    }

    public function equivalent(self $other): bool
    {
        if ($this->isSaturated !== $other->isSaturated || !self::sameKeys($this->roots, $other->roots)) {
            return false;
        }

        if (count($this->links) !== count($other->links)) {
            return false;
        }

        foreach ($this->links as $key => $targets) {
            if (!self::sameKeys($targets, $other->links[$key] ?? [])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, HeapRegion> $left
     * @param array<string, HeapRegion> $right
     */
    private static function sameKeys(array $left, array $right): bool
    {
        return count($left) === count($right) && array_diff_key($left, $right) === [];
    }

    /**
     * @param array<string, HeapRegion> $roots
     * @param array<string, array<string, HeapRegion>> $links
     */
    private static function bounded(array $roots, array $links): self
    {
        if (count($roots) > self::MAX_ROOTS) {
            return self::empty()->invalidate();
        }

        $edges = 0;

        foreach ($links as $targets) {
            $edges += count($targets);

            if ($edges > self::MAX_EDGES) {
                return self::empty()->invalidate();
            }
        }

        return new self($roots, $links);
    }
}
