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
 * Example: a domain of definitely assigned local variables.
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
