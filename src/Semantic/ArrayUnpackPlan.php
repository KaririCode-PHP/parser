<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

/**
 * Fresh value tree with surviving references and nested copy operands.
 *
 * Preconditions: exact keys and side-effect-free operands.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: an unpacked array with a numeric reference element.
 * References: PHP array unpacking semantics.
 */
final readonly class ArrayUnpackPlan
{
    /**
     * @param array<int|string, string> $references
     * @param array<int|string, ReferenceLiteralEntry> $entries
     */
    public function __construct(
        public ArraySnapshot $snapshot,
        public array $references = [],
        public array $entries = [],
    ) {}

    public static function empty(): self
    {
        return new self(ArraySnapshot::empty());
    }

    public function write(int|string $key, HeapCell $cell, ?string $slot = null, ?ReferenceLiteralEntry $entry = null): ?self
    {
        $snapshot = $this->snapshot->write($key, $cell);

        if ($snapshot === null) {
            return null;
        }

        $references = $this->references;
        $entries = $this->entries;
        unset($references[$key], $entries[$key]);

        if ($slot !== null) {
            $references[$key] = $slot;
        }

        if ($entry !== null) {
            $entries[$key] = $entry;
        }

        return new self(snapshot: $snapshot, references: $references, entries: $entries);
    }

    public function nextKey(): ?int
    {
        $maximum = null;

        foreach (array_keys($this->snapshot->orderedCells() ?? []) as $key) {
            if (is_int($key)) {
                $maximum = $maximum === null ? $key : max($maximum, $key);
            }
        }

        return $maximum === PHP_INT_MAX ? null : ($maximum === null ? 0 : $maximum + 1);
    }
}
