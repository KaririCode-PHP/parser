<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

/**
 * Immutable flat array value, with a definite set of keys.
 *
 * Preconditions: elements contain no PHP reference cells or nested arrays;
 * callers resolve scalar keys and exclude hidden effects. Order is unmodelled.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: ArraySnapshot::empty()->write('id', $cell).
 * References: PHP array value semantics and copy-on-write abstraction.
 */
final readonly class ArraySnapshot
{
    private const int MAX_CELLS = 128;

    /** @param array<int|string, HeapCell> $cells */
    private function __construct(private array $cells) {}

    public static function empty(): self
    {
        return new self([]);
    }

    public function read(int|string $key): ?HeapCell
    {
        return $this->cells[$key] ?? null;
    }

    public function write(int|string $key, HeapCell $cell): ?self
    {
        $cells = $this->cells;
        $cells[$key] = $cell;

        return count($cells) > self::MAX_CELLS ? null : new self($cells);
    }

    public function join(self $other): ?self
    {
        if (!self::sameKeys($this->cells, $other->cells)) {
            return null;
        }

        $cells = [];

        foreach ($this->cells as $key => $cell) {
            $cells[$key] = $cell->join($other->cells[$key]);
        }

        return new self($cells);
    }

    public function equivalent(self $other): bool
    {
        if (!self::sameKeys($this->cells, $other->cells)) {
            return false;
        }

        foreach ($this->cells as $key => $cell) {
            if (!$cell->equivalent($other->cells[$key])) {
                return false;
            }
        }

        return true;
    }

    public function containedPoints(): PointsToSet
    {
        $points = PointsToSet::nonHeap();

        foreach ($this->cells as $cell) {
            $points = $points->join($cell->points);
        }

        return $points;
    }

    /**
     * @param array<int|string, HeapCell> $left
     * @param array<int|string, HeapCell> $right
     */
    private static function sameKeys(array $left, array $right): bool
    {
        return count($left) === count($right) && array_diff_key($left, $right) === [];
    }
}
