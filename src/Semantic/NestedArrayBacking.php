<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

/**
 * Possible sharing of reference-bearing nested array backing by parent path.
 *
 * Preconditions: independent root owners; canonical initialized leaf paths;
 * reference-bearing subarray extraction tracks distinct parent identities.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: NestedArrayBacking::empty().
 * References: PHP recursive copy-on-write and may/must alias analysis.
 */
final readonly class NestedArrayBacking
{
    /** @param array<string, LocalAliasRelations> $groups */
    private function __construct(private array $groups, private LocalAliasRelations $extractions) {}

    public static function empty(): self
    {
        return new self([], LocalAliasRelations::empty());
    }

    /** @param array<string, non-empty-list<int|string>> $paths */
    public function share(string $target, string $source, array $paths): self
    {
        $groups = $this->groups;

        foreach ($paths as $path) {
            $key = self::parentKey($path);
            $relation = $groups[$key] ?? LocalAliasRelations::empty();
            $groups[$key] = $relation->bind($target, $source);
        }

        return new self($groups, $this->extractions);
    }

    /**
     * Cross-depth sharing connects canonical parent backing identities.
     * @param array<string, string> $pairs destination backing => source backing
     */
    public function shareExtraction(array $pairs): self
    {
        $relation = $this->extractions;

        foreach ($pairs as $target => $source) {
            $relation = $relation->bind($target, $source);
        }

        return new self($this->groups, $relation);
    }

    /** @param non-empty-list<int|string> $leaf */
    public function hasExtractionBacking(string $owner, array $leaf): bool
    {
        $backing = self::leafBacking($owner, $leaf);

        return count($this->extractions->affectedByWrite($backing)) > 1;
    }

    /**
     * @param non-empty-list<int|string> $leftLeaf
     * @param non-empty-list<int|string> $rightLeaf
     */
    public function mayShareExtraction(string $left, array $leftLeaf, string $right, array $rightLeaf): bool
    {
        return $this->extractions->mayAlias(self::leafBacking($left, $leftLeaf), self::leafBacking($right, $rightLeaf));
    }

    /** @param non-empty-list<int|string> $leaf */
    private static function leafBacking(string $owner, array $leaf): string
    {
        return ReferenceSlot::arrayBackingName($owner, array_slice(array: $leaf, offset: 0, length: -1));
    }

    /** @param non-empty-list<int|string> $path */
    private function separateExtraction(string $owner, array $path): LocalAliasRelations
    {
        $relation = $this->extractions;

        for ($i = 0; $i < count($path); ++$i) {
            $parent = array_slice(array: $path, offset: 0, length: $i);
            $relation = $relation->detach(ReferenceSlot::arrayBackingName($owner, $parent));
        }

        return $relation;
    }

    /** A direct exact leaf write separates its ancestor backing, not siblings.
     * @param non-empty-list<int|string> $path
     */
    public function separate(string $owner, array $path): self
    {
        $groups = $this->groups;
        $normalized = self::normalize($path);

        for ($i = 1; $i < count($normalized); ++$i) {
            $key = serialize(array_slice(array: $normalized, offset: 0, length: $i));

            if (isset($groups[$key])) {
                $groups[$key] = $groups[$key]->detach($owner);

                if ($groups[$key]->pairCount() === 0) {
                    unset($groups[$key]);
                }
            }
        }

        return new self($groups, $this->separateExtraction($owner, $path));
    }

    /** @param non-empty-list<int|string> $leaf */
    public function hasPendingLeaf(string $owner, array $leaf): bool
    {
        $relation = $this->groups[self::parentKey($leaf)] ?? null;

        return $relation !== null && count($relation->affectedByWrite($owner)) > 1;
    }

    public function hasOwner(string $owner): bool
    {
        foreach ($this->groups as $relation) {
            if (count($relation->affectedByWrite($owner)) > 1) {
                return true;
            }
        }

        return false;
    }

    public function mayShare(string $left, string $right): bool
    {
        foreach ($this->groups as $relation) {
            if ($relation->mayAlias($left, $right)) {
                return true;
            }
        }

        return false;
    }

    public function pairCount(): int
    {
        $count = $this->extractions->pairCount();

        foreach ($this->groups as $relation) {
            $count += $relation->pairCount();
        }

        return $count;
    }

    public function join(self $other): self
    {
        $groups = [];
        $empty = LocalAliasRelations::empty();

        foreach (array_keys($this->groups + $other->groups) as $key) {
            $left = $this->groups[$key] ?? $empty;
            $right = $other->groups[$key] ?? $empty;
            $groups[$key] = $left->join($right);
        }

        return new self($groups, $this->extractions->join($other->extractions));
    }

    public function equivalent(self $other): bool
    {
        if (count($this->groups) !== count($other->groups) || !$this->extractions->equivalent($other->extractions)) {
            return false;
        }

        foreach ($this->groups as $key => $relation) {
            $candidate = $other->groups[$key] ?? null;

            if ($candidate === null || !$relation->equivalent($candidate)) {
                return false;
            }
        }

        return true;
    }

    /** @param non-empty-list<int|string> $path */
    private static function parentKey(array $path): string
    {
        return serialize(array_slice(array: self::normalize($path), offset: 0, length: -1));
    }

    /**
     * @param non-empty-list<int|string> $path
     * @return non-empty-list<int|string>
     */
    private static function normalize(array $path): array
    {
        return array_map(static fn(int|string $key): int|string => array_key_first([$key => true]), $path);
    }
}
