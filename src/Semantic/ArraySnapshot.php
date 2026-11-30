<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;

/**
 * Immutable bounded array value with a definite set of keys.
 *
 * Preconditions: nested reference metadata belongs to the root snapshot;
 * logical element names are synchronized by HeapFlowState. Order is unmodelled.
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
     * @param array<string, non-empty-list<int|string>> $nestedReferences
     */
    private function __construct(
        private array $cells,
        private array $references = [],
        private array $nestedReferences = [],
    ) {}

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
        if ($this->hasNestedReferences() || !$this->acceptsCell($cell)) {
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

        return $this->references === [] && !($cell->array?->hasReferences() ?? false);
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

        if ($this->hasReferences()) {
            return null;
        }

        $child = $this->read($key)?->array?->writePath($tail, $cell);

        return $child === null ? null : $this->write($key, HeapCell::forArray($child));
    }

    public function hasNestedReferences(): bool
    {
        return $this->nestedReferences !== [];
    }

    public function hasReferences(): bool
    {
        return $this->references !== [] || $this->hasNestedReferences();
    }

    /** @return array<int|string, string> */
    public function referenceLayout(): array
    {
        $layout = $this->references;

        foreach ($this->nestedReferences as $slot => $_path) {
            $layout[$slot] = $slot;
        }

        return $layout;
    }

    /** @param non-empty-list<int|string> $path */
    public function withNestedReference(array $path, string $slot): ?self
    {
        $cell = $this->readPath($path);

        if ($this->references !== [] || count($path) < 2 || $cell === null || $cell->type->contains(Kind::Array_)) {
            return null;
        }

        $paths = $this->nestedReferences;
        $paths[$slot] = array_map(static fn(int|string $key): int|string => array_key_first([$key => true]), $path);
        ksort($paths, SORT_STRING);

        return new self(cells: $this->cells, references: [], nestedReferences: $paths);
    }

    /** @return array<string, non-empty-list<int|string>> */
    public function nestedReferencePaths(): array
    {
        return $this->nestedReferences;
    }

    public function hasNestedSlot(string $slot): bool
    {
        return isset($this->nestedReferences[$slot]);
    }

    /** Update an existing non-array leaf without changing the reference layout.
     * @param non-empty-list<int|string> $path
     */
    public function writeTrackedPath(array $path, HeapCell $cell): ?self
    {
        $old = $this->readPath($path);

        if ($old === null || $old->type->contains(Kind::Array_) || $cell->type->contains(Kind::Array_)) {
            return null;
        }

        $plain = new self($this->cells, $this->references);
        $updated = $plain->writePath($path, $cell);

        return $updated === null ? null : new self(
            cells: $updated->cells,
            references: $this->references,
            nestedReferences: $this->nestedReferences,
        );
    }

    /** @param non-empty-list<int|string> $path */
    public function withoutPath(array $path): ?self
    {
        if ($this->references !== []) {
            return null;
        }

        $plain = new self($this->cells);
        $updated = $plain->removePathValue($path);

        return $updated === null ? null : $this->retainOutsidePath($path, $updated);
    }

    /** @param non-empty-list<int|string> $path */
    private function removePathValue(array $path): ?self
    {
        $key = $path[0];
        $tail = array_slice($path, 1);

        if ($tail === []) {
            return $this->withoutElement($key);
        }

        $child = $this->read($key)?->array?->removePathValue($tail);

        return $child === null ? null : $this->write($key, HeapCell::forArray($child));
    }

    /** Replace a non-reference path and retire all tracked descendants.
     * @param non-empty-list<int|string> $path
     */
    public function replacePath(array $path, HeapCell $cell): ?self
    {
        if ($this->references !== []) {
            return null;
        }

        $plain = new self($this->cells);
        $updated = $plain->writePath($path, $cell);

        return $updated === null ? null : $this->retainOutsidePath($path, $updated);
    }

    /** @param non-empty-list<int|string> $path */
    private function retainOutsidePath(array $path, self $updated): self
    {
        $prefix = array_map(static fn(int|string $key): int|string => array_key_first([$key => true]), $path);
        $paths = $this->nestedReferences;

        foreach ($paths as $slot => $candidate) {
            if (array_slice(array: $candidate, offset: 0, length: count($prefix)) === $prefix) {
                unset($paths[$slot]);
            }
        }

        return new self(cells: $updated->cells, references: [], nestedReferences: $paths);
    }

    public function writeReferenceFact(int|string $key, HeapCell $cell): ?self
    {
        $path = $this->nestedReferences[$key] ?? null;

        return $path === null ? $this->write($key, $cell) : $this->writeTrackedPath($path, $cell);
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
        if (!isset($this->cells[$key]) || $this->hasNestedValues() || $this->hasNestedReferences()) {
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
        if ($this->hasNestedReferences()) {
            return $this->retainOutsidePath([$key], (new self($this->cells))->withoutElement($key));
        }

        $cells = $this->cells;
        $references = $this->references;
        unset($cells[$key], $references[$key]);

        return new self($cells, $references);
    }

    public function join(self $other): ?self
    {
        if ($this->references !== $other->references || $this->nestedReferences !== $other->nestedReferences
            || !self::sameKeys($this->cells, $other->cells)) {
            return null;
        }

        $cells = [];

        foreach ($this->cells as $key => $cell) {
            $cells[$key] = $cell->join($other->cells[$key]);
        }

        $joined = new self(cells: $cells, references: $this->references, nestedReferences: $this->nestedReferences);

        return $joined->withinBudget() ? $joined : null;
    }

    public function equivalent(self $other): bool
    {
        if ($this->references !== $other->references || $this->nestedReferences !== $other->nestedReferences
            || !self::sameKeys($this->cells, $other->cells)) {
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
