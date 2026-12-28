<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;

/**
 * Applies bounded certified function summaries without executing source.
 *
 * Preconditions: policy certifies exact callable and complete effects; only
 * simple initialized positional operands and independent scalar reference
 * targets are accepted. Unsupported transfers return null.
 * Thread-safety: immutable configuration.
 * Side effects: invokes deterministic proof callbacks only.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\FunctionEffectSummary;
 * use KaririCode\Parser\Core\Semantic\FunctionParameterEffect;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
 * use KaririCode\Parser\Core\Semantic\PhpArrayValues;
 * use KaririCode\Parser\Core\Semantic\PhpFunctionEffects;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $call = (new PhpParser())->parse('<?php \keep($total);')->ast?->children()[0]->children()[0];
 * assert($call instanceof FunctionCallNode);
 * $integer = AbstractType::of(AbstractTypeKind::Integer);
 * $identity = new FunctionEffectSummary([new FunctionParameterEffect($integer)], $integer, 0, false);
 * $state = HeapFlowState::empty()->assign('$total', $integer, PointsToSet::nonHeap());
 *
 * $effects = new PhpFunctionEffects(new HeapTransferPolicy(), new PhpArrayValues());
 * $result = $effects->evaluateSummary($call->arguments(), $state, $identity);
 *
 * assert($result !== null && $result->cell->type->equivalent($integer) && !$result->mayThrow);
 * ```
 *
 * References: abstract procedure summaries and points-to escape analysis.
 *
 * @experimental
 */
final readonly class PhpFunctionEffects
{
    public function __construct(
        private HeapTransferPolicy $policy,
        private PhpArrayValues $values,
    ) {}

    public function evaluate(Expr\FunctionCallNode $node, HeapFlowState $input): ?FunctionCallResult
    {
        $summary = $this->summary($node, $input);

        return $summary === null ? null : $this->evaluateSummary(nodes: $node->arguments(), input: $input, summary: $summary);
    }

    private function summary(Expr\FunctionCallNode $node, HeapFlowState $input): ?FunctionEffectSummary
    {
        $types = [];

        foreach ($node->arguments() as $argument) {
            $cell = $this->values->cell($argument, $input);

            if ($cell === null || !FunctionParameterEffect::scalar($cell->type)) {
                return $this->policy->functionSummary($node);
            }

            $types[] = $cell->type;
        }

        return $this->policy->specializedFunctionSummary($node, $types);
    }

    /** @param list<Node> $nodes */
    public function evaluateSummary(array $nodes, HeapFlowState $input, FunctionEffectSummary $summary): ?FunctionCallResult
    {
        if (count($nodes) !== count($summary->parameters)) {
            return null;
        }

        $arguments = $this->capture(nodes: $nodes, input: $input, summary: $summary);

        if ($arguments === null) {
            return null;
        }

        $result = $this->returned($summary, $arguments);

        if ($result === null) {
            return null;
        }

        $state = $this->apply(summary: $summary, arguments: $arguments, input: $input);

        return $state->isInvalidated() ? null : new FunctionCallResult(
            state: $state,
            cell: $result->cell,
            keys: $result->keys,
            mayThrow: $summary->mayThrow,
        );
    }

    /**
     * @param list<Node> $nodes
     * @return list<FunctionArgumentFact>|null
     */
    private function capture(array $nodes, HeapFlowState $input, FunctionEffectSummary $summary): ?array
    {
        $arguments = [];
        $seen = [];

        foreach ($nodes as $index => $argument) {
            $parameter = $summary->parameters[$index];
            $fact = $this->argument(node: $argument, input: $input, parameter: $parameter);

            if ($fact === null || !self::recordLocal(fact: $fact, parameter: $parameter, seen: $seen)) {
                return null;
            }

            $arguments[] = $fact;
        }

        return $arguments;
    }

    /** @param array<string, bool> $seen */
    private static function recordLocal(FunctionArgumentFact $fact, FunctionParameterEffect $parameter, array &$seen): bool
    {
        $name = $fact->local;

        if ($name === null) {
            return true;
        }

        $writes = $parameter->replacement !== null;

        if (isset($seen[$name]) && ($seen[$name] || $writes)) {
            return false;
        }

        $seen[$name] = $writes;

        return true;
    }

    private function argument(Node $node, HeapFlowState $input, FunctionParameterEffect $parameter): ?FunctionArgumentFact
    {
        $name = PhpExpressionTypes::localName($node);

        if ($name === null && !$node instanceof Expr\LiteralNode) {
            return null;
        }

        $cell = $this->values->cell($node, $input);

        if ($cell === null || $cell->type->isBottom() || !$cell->type->isSubtypeOf($parameter->accepted)) {
            return null;
        }

        if ($parameter->replacement !== null && !self::eligibleReference(name: $name, cell: $cell, input: $input)) {
            return null;
        }

        return new FunctionArgumentFact(cell: $cell, local: $name, keys: $this->values->keys($node, $input));
    }

    private static function eligibleReference(?string $name, HeapCell $cell, HeapFlowState $input): bool
    {
        return $name !== null && FunctionParameterEffect::scalar($cell->type)
            && count($input->types->aliasRelations()->affectedByWrite($name)) === 1
            && !$input->arrays->hasPendingBacking($name);
    }

    /** @param list<FunctionArgumentFact> $arguments */
    private function returned(FunctionEffectSummary $summary, array $arguments): ?FunctionArgumentFact
    {
        if ($summary->returnArgument === null) {
            return new FunctionArgumentFact(
                cell: new HeapCell($summary->returnType, PointsToSet::nonHeap()),
                local: null,
                keys: null,
            );
        }

        $argument = $arguments[$summary->returnArgument] ?? null;

        return $argument !== null && $argument->cell->type->isSubtypeOf($summary->returnType) ? $argument : null;
    }

    /** @param list<FunctionArgumentFact> $arguments */
    private function apply(FunctionEffectSummary $summary, array $arguments, HeapFlowState $input): HeapFlowState
    {
        foreach ($summary->parameters as $index => $parameter) {
            $input = self::applyParameter(parameter: $parameter, argument: $arguments[$index], input: $input);

            if ($input->isInvalidated()) {
                return $input;
            }
        }

        return $input;
    }

    private static function applyParameter(FunctionParameterEffect $parameter, FunctionArgumentFact $argument, HeapFlowState $input): HeapFlowState
    {
        if ($parameter->replacement !== null) {
            return $argument->local === null ? $input->invalidate() : $input->assign(
                name: $argument->local,
                type: $parameter->replacement,
                value: PointsToSet::nonHeap(),
            );
        }

        return $parameter->exposes ? $input->expose($argument->cell->array?->containedPoints() ?? $argument->cell->points) : $input;
    }
}
