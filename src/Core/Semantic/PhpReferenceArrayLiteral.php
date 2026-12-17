<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Plans exact value literals with reference-bearing array operands.
 *
 * Preconditions: only existing known arrays and side-effect-free operands;
 * duplicate keys and unpacking are rejected; explicit references are deferred.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: a literal containing a known reference-bearing local array.
 * References: PHP array copy-on-write.
 *
 * @experimental
 */
final readonly class PhpReferenceArrayLiteral
{
    public function __construct(private PhpArrayValues $values = new PhpArrayValues()) {}

    /** @param list<int|string> $prefix */
    public function plan(Expr\ArrayLiteralNode $node, HeapFlowState $input, array $prefix = []): ?ReferenceLiteralPlan
    {
        if (count($prefix) >= ArraySnapshot::MAX_DEPTH) {
            return null;
        }

        $snapshot = ArraySnapshot::empty();
        $entries = [];
        $explicitEntries = [];
        $explicit = false;

        foreach ($node->items() as $index => $item) {
            if ($item === null || $item->isUnpack()) {
                return null;
            }

            $key = $this->values->literalKey(item: $item, index: $index, explicit: $explicit);

            if ($key === null || $snapshot->read($key) !== null) {
                return null;
            }

            $value = $this->entry(node: $item->value(), input: $input, path: [...$prefix, $key]);

            if ($value === null) {
                return null;
            }

            $snapshot = $snapshot->write($key, $value[0]);

            if ($snapshot === null) {
                return null;
            }

            $entries = [...$entries, ...$value[1]];
            $explicitEntries = [...$explicitEntries, ...$value[2]];
            $explicit = $explicit || $item->key() !== null;
        }

        return new ReferenceLiteralPlan(snapshot: $snapshot, entries: $entries, explicitEntries: $explicitEntries);
    }

    /**
     * @param non-empty-list<int|string> $path
     * @return array{HeapCell, list<ReferenceLiteralEntry>, list<ExplicitReferenceLiteralEntry>}|null
     */
    private function entry(Node $node, HeapFlowState $input, array $path): ?array
    {
        if ($node instanceof Expr\ArrayLiteralNode) {
            $plan = $this->plan(node: $node, input: $input, prefix: $path);

            return $plan === null ? null : [HeapCell::forArray($plan->snapshot), $plan->entries, $plan->explicitEntries];
        }

        if ($node instanceof Expr\UnaryNode && $node->operator() === TokenKind::Ampersand && $node->isPrefix()) {
            return [
                new HeapCell(AbstractType::of(Kind::Null_), PointsToSet::nonHeap()),
                [],
                [new ExplicitReferenceLiteralEntry($path, $node->operand())],
            ];
        }

        $cell = $this->values->cell($node, $input);

        if ($cell !== null) {
            return [$cell, [], []];
        }

        $source = $this->values->referenceArraySource($node, $input);

        return $source === null ? null : $this->projectSource(input: $input, path: $path, source: $source);
    }

    /**
     * @param non-empty-list<int|string> $path
     * @param array{string, non-empty-list<int|string>|null} $source
     * @return array{HeapCell, list<ReferenceLiteralEntry>, list<ExplicitReferenceLiteralEntry>}|null
     */
    private function projectSource(HeapFlowState $input, array $path, array $source): ?array
    {
        $root = $input->arrays->valueOf($source[0]);
        $projected = $source[1] === null ? $root : $root?->projectSubarray($source[1]);

        if ($projected === null) {
            return null;
        }

        $cell = HeapCell::forArray($projected->withoutReferences());

        return [$cell, [new ReferenceLiteralEntry(
            path: $path,
            source: $source[0],
            sourcePath: $source[1] ?? [],
            projected: $projected,
        )], []];
    }
}
