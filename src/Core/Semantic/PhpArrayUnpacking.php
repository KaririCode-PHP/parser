<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Plans fresh array literals with exact ordered unpacking operands.
 *
 * Preconditions: known side-effect-free arrays with independent owners;
 * explicit references are deferred; no pending source backing.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\ArrayLiteralNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\PhpArrayUnpacking;
 * use KaririCode\Parser\Core\Semantic\PhpArrayValues;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $source = '<?php $defaults = [1, 2]; [0, ...$defaults];';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast !== null);
 * $items = $ast->children()[0]->children()[0]->children()[1];
 * $literal = $ast->children()[1]->children()[0];
 * assert($items instanceof ArrayLiteralNode && $literal instanceof ArrayLiteralNode);
 *
 * $values = new PhpArrayValues();
 * $state = HeapFlowState::empty();
 * $state = $state->assign(
 *     '$defaults',
 *     AbstractType::of(AbstractTypeKind::Array_),
 *     PointsToSet::unknown(),
 *     $values->literal($items, $state),
 * );
 * $plan = (new PhpArrayUnpacking($values))->plan('$all', $literal, $state);
 *
 * assert($plan !== null && count($plan->snapshot->orderedCells() ?? []) === 3);
 * ```
 *
 * References: PHP array unpacking and numeric key reindexing.
 *
 * @experimental
 */
final readonly class PhpArrayUnpacking
{
    public function __construct(private PhpArrayValues $values = new PhpArrayValues()) {}

    public function plan(string $target, Expr\ArrayLiteralNode $node, HeapFlowState $input): ?ArrayUnpackPlan
    {
        $plan = ArrayUnpackPlan::empty();
        $hasSpread = false;

        foreach ($node->items() as $item) {
            if ($item === null) {
                return null;
            }

            $hasSpread = $hasSpread || $item->isUnpack();
            $plan = $item->isUnpack()
                ? $this->spread(target: $target, node: $item->value(), input: $input, plan: $plan)
                : $this->ordinary(target: $target, item: $item, input: $input, plan: $plan);

            if ($plan === null) {
                return null;
            }
        }

        return $hasSpread ? $plan : null;
    }

    private function ordinary(string $target, Expr\ArrayItemNode $item, HeapFlowState $input, ArrayUnpackPlan $plan): ?ArrayUnpackPlan
    {
        $key = $item->key() === null ? $plan->nextKey() : $this->values->key($item->key());

        if ($key === null) {
            return null;
        }

        $node = $item->value();

        if ($node instanceof Expr\UnaryNode && $node->operator() === TokenKind::Ampersand && $node->isPrefix()) {
            return $plan->writeExplicit($key, $node->operand());
        }

        $cell = $this->values->cell($node, $input);

        if ($cell !== null) {
            return $plan->write($key, $cell);
        }

        $source = $this->source(target: $target, node: $node, input: $input);

        return $source === null ? null : $this->embed(plan: $plan, key: $key, source: $source);
    }

    /** @param array{string, list<int|string>, ArraySnapshot, LocalAliasRelations} $source */
    private function embed(ArrayUnpackPlan $plan, int|string $key, array $source): ?ArrayUnpackPlan
    {
        $entry = new ReferenceLiteralEntry(
            path: [$key],
            source: $source[0],
            sourcePath: $source[1],
            projected: $source[2],
        );

        return $plan->write(
            key: $key,
            cell: HeapCell::forArray($source[2]->withoutReferences()),
            entry: $source[2]->hasReferences() ? $entry : null,
        );
    }

    private function spread(string $target, Node $node, HeapFlowState $input, ArrayUnpackPlan $plan): ?ArrayUnpackPlan
    {
        $source = $this->source(target: $target, node: $node, input: $input);

        if ($source === null) {
            return null;
        }

        $cells = $source[2]->orderedCells();

        if ($cells === null) {
            return null;
        }

        foreach ($cells as $key => $cell) {
            $destination = is_int($key) ? $plan->nextKey() : $key;

            if ($destination === null) {
                return null;
            }

            $plan = $this->copyItem(
                plan: $plan,
                keys: [$key, $destination],
                cell: $cell,
                source: $source,
            );

            if ($plan === null) {
                return null;
            }
        }

        return $plan;
    }

    /** @return array{string, list<int|string>, ArraySnapshot, LocalAliasRelations}|null */
    private function source(string $target, Node $node, HeapFlowState $input): ?array
    {
        $name = PhpExpressionTypes::localName($node);
        $path = [];

        if ($node instanceof Expr\ArrayAccessNode) {
            $access = $this->values->accessPath($node);

            if ($access === null) {
                return null;
            }

            [$name, $path] = $access;
        }

        if ($name === null || $name === $target || !$this->eligibleOwner($name, $input)) {
            return null;
        }

        $root = $input->arrays->valueOf($name);
        $snapshot = $path === [] ? $root : $root?->projectSubarray($path);

        return $snapshot === null ? null : [$name, $path, $snapshot, $input->types->aliasRelations()];
    }

    private function eligibleOwner(string $name, HeapFlowState $input): bool
    {
        return $input->types->typeOf($name)->equivalent(AbstractType::of(Kind::Array_))
            && count($input->types->aliasRelations()->affectedByWrite($name)) === 1
            && !$input->arrays->hasPendingBacking($name);
    }

    /**
     * @param array{int|string, int|string} $keys
     * @param array{string, list<int|string>, ArraySnapshot, LocalAliasRelations} $source
     */
    private function copyItem(ArrayUnpackPlan $plan, array $keys, HeapCell $cell, array $source): ?ArrayUnpackPlan
    {
        [$key, $destination] = $keys;
        $slot = $source[2]->referenceSlot($key);

        if ($slot !== null) {
            $definite = count($source[3]->definiteWriteTargets($slot));

            if ($definite !== count($source[3]->affectedByWrite($slot))) {
                return null;
            }

            return $plan->write(key: $destination, cell: $cell, slot: $definite > 1 ? $slot : null);
        }

        if ($cell->type->contains(Kind::Array_)) {
            return $this->copyChild(plan: $plan, keys: $keys, source: $source);
        }

        return $plan->write($destination, $cell);
    }

    /**
     * @param array{int|string, int|string} $keys
     * @param array{string, list<int|string>, ArraySnapshot, LocalAliasRelations} $source
     */
    private function copyChild(ArrayUnpackPlan $plan, array $keys, array $source): ?ArrayUnpackPlan
    {
        [$key, $destination] = $keys;
        $projected = $source[2]->projectSubarray([$key]);

        if ($projected === null) {
            return null;
        }

        $entry = new ReferenceLiteralEntry(
            path: [$destination],
            source: $source[0],
            sourcePath: [...$source[1], $key],
            projected: $projected,
        );

        return $plan->write(
            key: $destination,
            cell: HeapCell::forArray($projected->withoutReferences()),
            entry: $projected->hasReferences() ? $entry : null,
        );
    }
}
