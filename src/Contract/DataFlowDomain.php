<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\FlowEdgeKind;

/**
 * Forward abstract interpretation over labelled CFG edges.
 *
 * Preconditions: immutable states; monotone transfer and associative,
 * commutative, idempotent join; equivalent compares semantic equality.
 * A null transfer means the edge is infeasible, not an empty fact set.
 * Thread-safety: domain implementations must not mutate supplied states.
 * Side effects: none; callbacks must terminate and be deterministic.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Contract\DataFlowDomain;
 * use KaririCode\Parser\Core\AST\Expr\AssignNode;
 * use KaririCode\Parser\Core\AST\Expr\VariableNode;
 * use KaririCode\Parser\Core\AST\Node;
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
 * use KaririCode\Parser\Core\Semantic\DataFlowSolver;
 * use KaririCode\Parser\Enum\FlowEdgeKind;
 *
 * $assigned = new class implements DataFlowDomain {
 *     public function transfer(?Node $node, object $input, FlowEdgeKind $edge): ?object
 *     {
 *         $expression = $node instanceof ExpressionStmtNode ? $node->expression() : null;
 *         $target = $expression instanceof AssignNode ? $expression->target() : null;
 *
 *         return $target instanceof VariableNode
 *             ? (object) ['names' => $input->names + [$target->name() => true]]
 *             : $input;
 *     }
 *
 *     public function join(object $left, object $right): object
 *     {
 *         return (object) ['names' => array_intersect_key($left->names, $right->names)];
 *     }
 *
 *     public function equivalent(object $left, object $right): bool
 *     {
 *         return $left->names == $right->names;
 *     }
 * };
 *
 * $body = (new PhpParser())->parse('<?php $total = 0; $tax = 1;')->ast;
 * assert($body instanceof BlockNode);
 * $graph = ControlFlowBuilder::build($body);
 * assert($graph !== null);
 * $states = DataFlowSolver::solve($graph, $assigned, (object) ['names' => []]);
 * assert(count($states[$graph->exit]->names) === 2);
 * ```
 *
 * References: Kildall's worklist algorithm, abstract interpretation.
 *
 * @template T of object
 *
 * @experimental
 */
interface DataFlowDomain
{
    /**
     * @param T $input
     * @return T|null
     */
    public function transfer(?Node $node, object $input, FlowEdgeKind $edge): ?object;

    /**
     * @param T $left
     * @param T $right
     * @return T
     */
    public function join(object $left, object $right): object;

    /**
     * @param T $left
     * @param T $right
     */
    public function equivalent(object $left, object $right): bool;
}
