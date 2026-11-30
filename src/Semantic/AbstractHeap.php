<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

/**
 * Bounded immutable map from abstract memory cells to value types.
 *
 * Preconditions: locations denote canonical cells; a strong update requires
 * external proof of a single concrete target with no hidden writes.
 * Thread-safety: immutable.
 * Side effects: none; saturation permanently discards heap facts.
 * Example: AbstractHeap::empty()->write($location, $type).
 * References: field-sensitive abstract stores and weak/strong updates.
 */
final readonly class AbstractHeap
{
    private const int MAX_CELLS = 1024;

    /** @param array<string, AbstractType> $cells */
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
        return $this->cells[$location->key()] ?? AbstractType::unknown();
    }

    public function write(MemoryLocation $location, AbstractType $type, bool $singleton = false): self
    {
        if ($type->isBottom()) {
            throw new \InvalidArgumentException('A reachable heap cannot contain an impossible value');
        }

        if ($this->isSaturated) {
            return $this;
        }

        $cells = $this->cells;
        $updated = $singleton ? $type : $this->read($location)->join($type);
        self::store(cells: $cells, key: $location->key(), type: $updated);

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
            self::store(cells: $cells, key: $key, type: $left->join($other->cells[$key]));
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

    /** @param array<string, AbstractType> $cells */
    private static function store(array &$cells, string $key, AbstractType $type): void
    {
        if ($type->isUnknown()) {
            unset($cells[$key]);
        } else {
            $cells[$key] = $type;
        }
    }
}
