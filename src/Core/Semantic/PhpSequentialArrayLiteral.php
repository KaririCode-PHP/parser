<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Bounded literal evaluation with an immutable threaded heap state.
 *
 * Preconditions: independent written locals, no ambient or destructor effects;
 * dependent effects require a runtime-specific item order proof.
 * Thread-safety: immutable configuration.
 * Side effects: invokes the caller's order proof, never executes PHP source.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\ArrayLiteralNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
 * use KaririCode\Parser\Core\Semantic\PhpArrayValues;
 * use KaririCode\Parser\Core\Semantic\PhpSequentialArrayLiteral;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $literal = (new PhpParser())->parse('<?php [$qty = 2, 3];')->ast?->children()[0]->children()[0];
 * assert($literal instanceof ArrayLiteralNode);
 *
 * $sequential = new PhpSequentialArrayLiteral(new PhpArrayValues(), new HeapTransferPolicy());
 * $result = $sequential->evaluate($literal, HeapFlowState::empty());
 *
 * assert($result !== null && $result[0]->types->typeOf('$qty')->equivalent(
 *     AbstractType::of(AbstractTypeKind::Integer),
 * ));
 * ```
 *
 * References: PHP array creation, assignment and unpacking semantics.
 *
 * @experimental
 */
final readonly class PhpSequentialArrayLiteral
{
    private const int MAX_NODES = 512;

    public function __construct(
        private PhpArrayValues $values,
        private HeapTransferPolicy $policy,
    ) {}

    /** @return array{HeapFlowState, ArraySnapshot}|null */
    public function evaluate(Expr\ArrayLiteralNode $node, HeapFlowState $input): ?array
    {
        $footprint = $this->footprint($node, $input);

        if ($footprint === null || (!$footprint && !$this->policy->orderedLiteralEffects($node))) {
            return null;
        }

        return $this->literal(node: $node, input: $input, depth: 1);
    }

    /**
     * True: every written local occurs only once, so accepted effects commute.
     * False: an item order proof is required. Null: unsupported or no effects.
     */
    private function footprint(Expr\ArrayLiteralNode $node, HeapFlowState $input): ?bool
    {
        $pending = [$node];
        $reads = [];
        $writes = [];
        $visited = 0;

        while ($pending !== []) {
            $current = array_pop($pending);

            if (++$visited > self::MAX_NODES) {
                return null;
            }

            if ($current instanceof Expr\VariableNode && !self::recordVariable($current, $reads)) {
                return null;
            }

            if ($current instanceof Expr\AssignNode && !$this->recordWrite(node: $current, input: $input, writes: $writes)) {
                return null;
            }

            foreach ($current->children() as $child) {
                $pending[] = $child;
            }

            if (count($pending) > self::MAX_NODES) {
                return null;
            }
        }

        return $writes === [] ? null : self::independentEffects($writes, $reads);
    }

    /** @param array<string, true> $writes */
    private function recordWrite(Expr\AssignNode $node, HeapFlowState $input, array &$writes): bool
    {
        $name = $this->writeTarget($node, $input);

        if ($name === null) {
            return false;
        }

        $writes[$name] = true;

        return true;
    }

    /** @param array<string, int> $reads */
    private static function recordVariable(Expr\VariableNode $node, array &$reads): bool
    {
        $name = PhpExpressionTypes::localName($node);

        if ($name === null) {
            return false;
        }

        $reads[$name] = ($reads[$name] ?? 0) + 1;

        return true;
    }

    /**
     * @param array<string, true> $writes
     * @param array<string, int> $reads
     */
    private static function independentEffects(array $writes, array $reads): bool
    {
        foreach ($writes as $name => $_) {
            if (($reads[$name] ?? 0) !== 1) {
                return false;
            }
        }

        return true;
    }

    private function writeTarget(Expr\AssignNode $node, HeapFlowState $input): ?string
    {
        $name = PhpExpressionTypes::localName($node->target());

        if ($node->operator() !== TokenKind::Assign || $name === null
            || count($input->types->aliasRelations()->affectedByWrite($name)) !== 1
            || $input->arrays->hasPendingBacking($name)
            || ($input->arrays->valueOf($name)?->hasReferences() ?? false)) {
            return null;
        }

        return $name;
    }

    /** @return array{HeapFlowState, ArraySnapshot}|null */
    private function literal(Expr\ArrayLiteralNode $node, HeapFlowState $input, int $depth): ?array
    {
        if ($depth > ArraySnapshot::MAX_DEPTH) {
            return null;
        }

        $plan = ArrayUnpackPlan::empty();

        foreach ($node->items() as $item) {
            if ($item === null) {
                return null;
            }

            $evaluated = $this->value(node: $item->value(), input: $input, depth: $depth);

            if ($evaluated === null) {
                return null;
            }

            [$input, $cell] = $evaluated;
            $plan = $this->addItem(item: $item, cell: $cell, plan: $plan);

            if ($plan === null) {
                return null;
            }
        }

        return [$input, $plan->snapshot];
    }

    private function addItem(Expr\ArrayItemNode $item, HeapCell $cell, ArrayUnpackPlan $plan): ?ArrayUnpackPlan
    {
        if ($item->isUnpack()) {
            return $item->key() === null ? $this->spread($cell, $plan) : null;
        }

        // A literal key cannot be affected by the value expression.
        $key = $item->key() === null ? $plan->nextKey() : $this->values->key($item->key());

        return $key === null ? null : $plan->write($key, $cell);
    }

    private function spread(HeapCell $cell, ArrayUnpackPlan $plan): ?ArrayUnpackPlan
    {
        $snapshot = $cell->array;

        if ($snapshot === null || $snapshot->hasReferences()) {
            return null;
        }

        $cells = $snapshot->orderedCells();

        if ($cells === null) {
            return null;
        }

        foreach ($cells as $key => $value) {
            $destination = is_int($key) ? $plan->nextKey() : $key;
            $plan = $destination === null ? null : $plan->write($destination, $value);

            if ($plan === null) {
                return null;
            }
        }

        return $plan;
    }

    /** @return array{HeapFlowState, HeapCell}|null */
    private function value(Node $node, HeapFlowState $input, int $depth): ?array
    {
        if ($node instanceof Expr\ArrayLiteralNode) {
            $evaluated = $this->literal(node: $node, input: $input, depth: $depth + 1);

            return $evaluated === null ? null : [$evaluated[0], HeapCell::forArray($evaluated[1])];
        }

        if ($node instanceof Expr\AssignNode) {
            return $this->assignment(node: $node, input: $input, depth: $depth);
        }

        $cell = $this->values->cell(node: $node, input: $input, depth: $depth);

        return $cell === null ? null : [$input, $cell];
    }

    /** @return array{HeapFlowState, HeapCell}|null */
    private function assignment(Expr\AssignNode $node, HeapFlowState $input, int $depth): ?array
    {
        $name = $this->writeTarget($node, $input);

        if ($name === null || $node->value() instanceof Expr\AssignNode) {
            return null;
        }

        $evaluated = $this->value(node: $node->value(), input: $input, depth: $depth);

        if ($evaluated === null) {
            return null;
        }

        [$input, $cell] = $evaluated;
        $state = $input->assignCell(
            name: $name,
            cell: $cell,
            keys: $this->values->keys($node->value(), $input),
        );

        return $state->isInvalidated() ? null : [$state, $cell];
    }
}
