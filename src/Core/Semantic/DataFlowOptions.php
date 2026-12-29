<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\Parser\ResourceBudget;

/**
 * Bounds one forward analysis; non-positive limits allow no work.
 *
 * Preconditions: a shared budget, if supplied, belongs to this parse.
 * Thread-safety: immutable configuration; budget is parse-local.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Contract\DataFlowDomain;
 * use KaririCode\Parser\Core\AST\Node;
 * use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
 * use KaririCode\Parser\Core\Semantic\DataFlowOptions;
 * use KaririCode\Parser\Core\Semantic\DataFlowSolver;
 * use KaririCode\Parser\Enum\FlowEdgeKind;
 *
 * $graph = new ControlFlowGraph(0, 1, [0 => null, 1 => null], [
 *     0 => [['to' => 1, 'kind' => FlowEdgeKind::Next]],
 * ]);
 * $domain = new class implements DataFlowDomain {
 *     public function transfer(?Node $node, object $input, FlowEdgeKind $edge): ?object
 *     {
 *         return $input;
 *     }
 *
 *     public function join(object $left, object $right): object
 *     {
 *         return $left;
 *     }
 *
 *     public function equivalent(object $left, object $right): bool
 *     {
 *         return true;
 *     }
 * };
 *
 * $options = new DataFlowOptions(maxSteps: 0);
 * assert(DataFlowSolver::solve($graph, $domain, new stdClass(), $options) === null);
 * ```
 *
 * References: bounded fixed-point iteration.
 *
 * @experimental
 */
final readonly class DataFlowOptions
{
    public function __construct(
        public int $maxSteps = 100000,
        public ?ResourceBudget $budget = null,
    ) {}
}
