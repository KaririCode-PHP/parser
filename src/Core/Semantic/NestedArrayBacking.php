<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Unified physical backing relation for root, nested and rebased arrays.
 *
 * Preconditions: independent owners and exact canonical parent paths;
 * sharing edges represent deferred copy-on-write, not PHP reference cells.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\NestedArrayBacking;
 *
 * // $copy shares the physical storage behind $cart['items']['total']
 * $backing = NestedArrayBacking::empty()->share('$copy', '$cart', ['total' => ['items', 'total']]);
 *
 * assert($backing->pairCount() > 0);
 * assert($backing->hasPendingLeaf('$cart', ['items', 'total']));
 * $separated = $backing->separate('$copy', ['items', 'total']);
 * assert(!$separated->hasPendingLeaf('$cart', ['items', 'total']));
 * ```
 *
 * References: PHP copy-on-write and forward may/must alias analysis.
 *
 * @experimental
 */
final readonly class NestedArrayBacking
{
    private function __construct(private LocalAliasRelations $relation) {}

    public static function empty(): self
    {
        return new self(LocalAliasRelations::empty());
    }

    /** @param array<string, non-empty-list<int|string>> $paths */
    public function share(string $target, string $source, array $paths): self
    {
        $pairs = [];

        foreach ($paths as $path) {
            $pairs[self::leafBacking($target, $path)] = self::leafBacking($source, $path);
        }

        return $this->sharePairs($pairs);
    }

    /** @param array<string, string> $pairs destination backing => source backing */
    public function sharePairs(array $pairs): self
    {
        $relation = $this->relation;

        foreach ($pairs as $target => $source) {
            $relation = $relation->bind($target, $source);
        }

        return new self($relation);
    }

    /** @param non-empty-list<int|string> $path */
    public function separate(string $owner, array $path): self
    {
        $relation = $this->relation;

        for ($i = 0; $i < count($path); ++$i) {
            $parent = array_slice(array: $path, offset: 0, length: $i);
            $relation = $relation->detach(ReferenceSlot::arrayBackingName($owner, $parent));
        }

        return new self($relation);
    }

    /** @param non-empty-list<int|string> $leaf */
    public function hasPendingLeaf(string $owner, array $leaf): bool
    {
        return $this->hasPendingIdentity(self::leafBacking($owner, $leaf));
    }

    public function hasPendingRoot(string $owner): bool
    {
        return $this->hasPendingIdentity(ReferenceSlot::arrayBackingName($owner, []));
    }

    private function hasPendingIdentity(string $identity): bool
    {
        return count($this->relation->affectedByWrite($identity)) > 1;
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    public function mayShareParents(array $left, array $right): bool
    {
        $candidates = array_fill_keys($right, true);

        foreach ($left as $identity) {
            if (array_intersect_key($candidates, array_flip($this->relation->affectedByWrite($identity))) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @param non-empty-list<int|string> $leaf */
    private static function leafBacking(string $owner, array $leaf): string
    {
        return ReferenceSlot::arrayBackingName($owner, array_slice(array: $leaf, offset: 0, length: -1));
    }

    public function pairCount(): int
    {
        return $this->relation->pairCount();
    }

    public function join(self $other): self
    {
        return new self($this->relation->join($other->relation));
    }

    public function equivalent(self $other): bool
    {
        return $this->relation->equivalent($other->relation);
    }
}
