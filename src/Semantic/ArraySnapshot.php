<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

/**
 * Immutable flat array value, with a definite set of keys.
 *
 * Preconditions: flat values only; reference slots are logical element names
 * synchronized by HeapFlowState. Order is unmodelled.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: ArraySnapshot::empty()->write('id', $cell).
 * References: PHP array value semantics and copy-on-write abstraction.
 */
final readonly class ArraySnapshot
{
    private const int MAX_CELLS = 128;

    /**
     * @param array<int|string, HeapCell> $cells
     * @param array<int|string, string> $references
     */
    private function __construct(private array $cells, private array $references = []) {}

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

        return count($cells) > self::MAX_CELLS ? null : new self($cells, $this->references);
    }

    /** @return array<int|string, string> */
    public function referenceSlots(): array
    {
        return $this->references;
    }

    public function referenceSlot(int|string $key): ?string
    {
        return $this->references[$key] ?? null;
    }

    public function withReferenceSlot(int|string $key, string $slot): self
    {
        if (!isset($this->cells[$key])) {
            throw new \InvalidArgumentException('Reference requires an initialized element');
        }

        $references = $this->references;
        $references[$key] = $slot;
        ksort($references, SORT_STRING);

        return new self($this->cells, $references);
    }

    public function withoutReferences(): self
    {
        return new self($this->cells);
    }

    public function withoutElement(int|string $key): self
    {
        $cells = $this->cells;
        $references = $this->references;
        unset($cells[$key], $references[$key]);

        return new self($cells, $references);
    }

    public function join(self $other): ?self
    {
        if ($this->references !== $other->references || !self::sameKeys($this->cells, $other->cells)) {
            return null;
        }

        $cells = [];

        foreach ($this->cells as $key => $cell) {
            $cells[$key] = $cell->join($other->cells[$key]);
        }

        return new self($cells, $this->references);
    }

    public function equivalent(self $other): bool
    {
        if ($this->references !== $other->references || !self::sameKeys($this->cells, $other->cells)) {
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
