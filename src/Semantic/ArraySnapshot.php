<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;

/**
 * Immutable bounded array value with a definite set of keys.
 *
 * Preconditions: nested values are reference-free; flat reference slots are
 * logical element names synchronized by HeapFlowState. Order is unmodelled.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: ArraySnapshot::empty()->write('id', $cell).
 * References: PHP array value semantics and copy-on-write abstraction.
 */
final readonly class ArraySnapshot
{
    public const int MAX_DEPTH = 8;
    private const int MAX_CELLS = 128;
    private const int MAX_TREE_CELLS = 512;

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
        if (!$this->acceptsCell($cell)) {
            return null;
        }

        $cells = $this->cells;
        $cells[$key] = $cell;
        $updated = new self($cells, $this->references);

        return $updated->withinBudget() ? $updated : null;
    }

    private function acceptsCell(HeapCell $cell): bool
    {
        if (!$cell->type->contains(Kind::Array_)) {
            return $cell->array === null;
        }

        return $this->references === [] && ($cell->array?->referenceSlots() ?? []) === [];
    }

    private function withinBudget(): bool
    {
        return count($this->cells) <= self::MAX_CELLS
            && $this->depth() <= self::MAX_DEPTH
            && $this->treeCells() <= self::MAX_TREE_CELLS;
    }

    public function depth(): int
    {
        $depth = 1;

        foreach ($this->cells as $cell) {
            $depth = max($depth, 1 + ($cell->array?->depth() ?? 0));
        }

        return $depth;
    }

    public function treeCells(): int
    {
        $size = count($this->cells);

        foreach ($this->cells as $cell) {
            $size += $cell->array?->treeCells() ?? 0;
        }

        return $size;
    }

    public function hasNestedValues(): bool
    {
        foreach ($this->cells as $cell) {
            if ($cell->type->contains(Kind::Array_)) {
                return true;
            }
        }

        return false;
    }

    /** @param non-empty-list<int|string> $path */
    public function readPath(array $path): ?HeapCell
    {
        $key = $path[0];
        $cell = $this->read($key);

        $tail = array_slice($path, 1);

        return $tail === [] ? $cell : $cell?->array?->readPath($tail);
    }

    /** @param non-empty-list<int|string> $path */
    public function writePath(array $path, HeapCell $cell): ?self
    {
        $key = $path[0];

        $tail = array_slice($path, 1);

        if ($tail === []) {
            return $this->write($key, $cell);
        }

        if ($this->references !== []) {
            return null;
        }

        $child = $this->read($key)?->array?->writePath($tail, $cell);

        return $child === null ? null : $this->write($key, HeapCell::forArray($child));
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
        if (!isset($this->cells[$key]) || $this->hasNestedValues()) {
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

        $joined = new self($cells, $this->references);

        return $joined->withinBudget() ? $joined : null;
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
            $points = $points->join($cell->array?->containedPoints() ?? $cell->points);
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
