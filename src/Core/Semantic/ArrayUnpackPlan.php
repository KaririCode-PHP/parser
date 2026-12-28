<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;

/**
 * Fresh value tree with surviving references and nested copy operands.
 *
 * Preconditions: exact keys and side-effect-free operands.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\ArrayUnpackPlan;
 * use KaririCode\Parser\Core\Semantic\HeapCell;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $sku = new HeapCell(AbstractType::of(AbstractTypeKind::String_), PointsToSet::nonHeap());
 *
 * $plan = ArrayUnpackPlan::empty()->write(0, $sku, slot: '$firstSku');
 * assert($plan !== null);
 * assert($plan->references === [0 => '$firstSku']);
 * assert($plan->nextKey() === 1);
 * ```
 *
 * References: PHP array unpacking semantics.
 *
 * @experimental
 */
final readonly class ArrayUnpackPlan
{
    /**
     * @param array<int|string, string> $references
     * @param array<int|string, ReferenceLiteralEntry> $entries
     * @param array<int|string, ExplicitReferenceLiteralEntry> $explicitEntries
     */
    public function __construct(
        public ArraySnapshot $snapshot,
        public array $references = [],
        public array $entries = [],
        public array $explicitEntries = [],
    ) {}

    public static function empty(): self
    {
        return new self(ArraySnapshot::empty());
    }

    public function write(int|string $key, HeapCell $cell, ?string $slot = null, ?ReferenceLiteralEntry $entry = null): ?self
    {
        if (isset($this->explicitEntries[$key])) {
            return null;
        }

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

        return new self(
            snapshot: $snapshot,
            references: $references,
            entries: $entries,
            explicitEntries: $this->explicitEntries,
        );
    }

    public function writeExplicit(int|string $key, Node $operand): ?self
    {
        $updated = $this->write($key, new HeapCell(AbstractType::of(Kind::Null_), PointsToSet::nonHeap()));

        if ($updated === null) {
            return null;
        }

        $entries = $updated->explicitEntries;
        $entries[$key] = new ExplicitReferenceLiteralEntry([$key], $operand);

        return new self(
            snapshot: $updated->snapshot,
            references: $updated->references,
            entries: $updated->entries,
            explicitEntries: $entries,
        );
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
