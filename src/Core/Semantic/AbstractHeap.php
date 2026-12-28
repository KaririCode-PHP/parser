<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Bounded immutable map from abstract memory cells to type and points-to facts.
 *
 * Preconditions: locations denote canonical cells; a strong update requires
 * external proof of a single concrete target with no hidden writes.
 * Thread-safety: immutable.
 * Side effects: none; saturation permanently discards heap facts.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractHeap;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Core\Semantic\MemoryLocation;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $region = new HeapRegion(HeapRegionKind::Object_, 'new Order');
 * $total = MemoryLocation::property($region, 'total');
 *
 * $heap = AbstractHeap::empty()->write($total, AbstractType::of(AbstractTypeKind::Integer));
 * assert($heap->read($total)->contains(AbstractTypeKind::Integer));
 * assert($heap->forgetRegion($region)->read($total)->isUnknown());
 * ```
 *
 * References: field-sensitive abstract stores and weak/strong updates.
 *
 * @experimental
 */
final readonly class AbstractHeap
{
    private const int MAX_CELLS = 1024;

    /** @param array<string, HeapCell> $cells */
    private function __construct(private array $cells, public bool $isSaturated = false) {}

    public static function empty(): self
    {
        return new self([]);
    }

    public function invalidate(): self
    {
        return $this->isSaturated ? $this : new self([], true);
    }

    public function read(MemoryLocation $location): AbstractType
    {
        return $this->readCell($location)->type;
    }

    public function readPoints(MemoryLocation $location): PointsToSet
    {
        return $this->readCell($location)->points;
    }

    private function readCell(MemoryLocation $location): HeapCell
    {
        return $this->cells[$location->key()] ?? HeapCell::unknown();
    }

    public function write(MemoryLocation $location, AbstractType $type, bool $singleton = false, ?PointsToSet $points = null): self
    {
        if ($type->isBottom()) {
            throw new \InvalidArgumentException('A reachable heap cannot contain an impossible value');
        }

        if ($this->isSaturated) {
            return $this;
        }

        $cells = $this->cells;
        $value = new HeapCell($type, $points ?? PointsToSet::unknown());
        $updated = $singleton ? $value : $this->readCell($location)->join($value);
        self::store(cells: $cells, key: $location->key(), cell: $updated);

        return count($cells) > self::MAX_CELLS ? $this->invalidate() : new self($cells);
    }

    public function forgetRegion(HeapRegion $region): self
    {
        if ($this->isSaturated) {
            return $this;
        }

        $prefix = $region->key() . ':';
        $cells = $this->cells;

        foreach ($cells as $key => $_type) {
            if (str_starts_with($key, $prefix)) {
                unset($cells[$key]);
            }
        }

        return new self($cells);
    }

    public function join(self $other): self
    {
        if ($this->isSaturated || $other->isSaturated) {
            return $this->invalidate();
        }

        $cells = [];

        foreach (array_intersect_key($this->cells, $other->cells) as $key => $left) {
            self::store(cells: $cells, key: $key, cell: $left->join($other->cells[$key]));
        }

        return new self($cells);
    }

    public function equivalent(self $other): bool
    {
        if ($this->isSaturated !== $other->isSaturated || count($this->cells) !== count($other->cells)) {
            return false;
        }

        foreach ($this->cells as $key => $type) {
            $candidate = $other->cells[$key] ?? null;

            if ($candidate === null || !$type->equivalent($candidate)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, HeapCell> $cells */
    private static function store(array &$cells, string $key, HeapCell $cell): void
    {
        if ($cell->isUnknown()) {
            unset($cells[$key]);
        } else {
            $cells[$key] = $cell;
        }
    }
}
