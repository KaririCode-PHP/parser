<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
use KaririCode\Parser\Core\AST\Expr\StaticCallNode;

/**
 * Applies every certified method effect alternative to the same input.
 *
 * Preconditions: exhaustive dispatch and compatible positional operands.
 * Thread-safety: immutable configuration.
 * Side effects: invokes only the configured semantic policy.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\StaticCallNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
 * use KaririCode\Parser\Core\Semantic\PhpArrayValues;
 * use KaririCode\Parser\Core\Semantic\PhpFunctionEffects;
 * use KaririCode\Parser\Core\Semantic\PhpMethodEffects;
 *
 * $call = (new PhpParser())->parse('<?php Fee::flat();')->ast?->children()[0]->children()[0];
 * assert($call instanceof StaticCallNode);
 * $policy = new HeapTransferPolicy();
 * $effects = new PhpMethodEffects($policy, new PhpFunctionEffects($policy, new PhpArrayValues()));
 *
 * // the default policy certifies no method, so the call cannot be evaluated
 * assert($effects->evaluate($call, HeapFlowState::empty()) === null);
 * ```
 *
 * References: abstract interpretation of polymorphic calls.
 *
 * @experimental
 */
final readonly class PhpMethodEffects
{
    public function __construct(
        private HeapTransferPolicy $policy,
        private PhpFunctionEffects $effects,
    ) {}

    public function evaluate(MethodCallNode|StaticCallNode $node, HeapFlowState $input): ?FunctionCallResult
    {
        $summaries = $this->policy->methodSummaries($node, $input);

        if ($summaries === null) {
            return $node instanceof MethodCallNode ? $this->policy->receiverEffects($node, $input) : null;
        }

        $result = null;

        foreach ($summaries as $summary) {
            $alternative = $this->effects->evaluateSummary(nodes: $node->arguments(), input: $input, summary: $summary);

            if ($alternative === null) {
                return null;
            }

            $result = $result === null ? $alternative : self::join($result, $alternative);
        }

        return $result;
    }

    private static function join(FunctionCallResult $left, FunctionCallResult $right): FunctionCallResult
    {
        return new FunctionCallResult(
            state: $left->state->join($right->state),
            cell: $left->cell->join($right->cell),
            keys: $left->keys === $right->keys ? $left->keys : null,
            mayThrow: $left->mayThrow || $right->mayThrow,
        );
    }
}
