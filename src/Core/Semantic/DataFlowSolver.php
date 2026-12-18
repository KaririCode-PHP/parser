<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Contract\DataFlowDomain;
use KaririCode\Parser\ValueObject\Span;

/**
 * Bounded forward fixed-point solver over a statement-level CFG.
 *
 * Preconditions: well-formed graph, immutable abstract states, monotone
 * domain operations and a finite-height domain for guaranteed convergence.
 * Thread-safety: stateless; the worklist belongs to one invocation.
 * Side effects: checks resource budget and invokes domain operations.
 * Example: DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $state).
 * References: Kildall's worklist algorithm, abstract interpretation.
 *
 * @experimental
 */
final class DataFlowSolver
{
    /**
     * Missing vertex keys denote unreachable/infeasible vertices.
     * Null denotes exhaustion or invalid endpoints; no partial facts escape.
     *
     * @template T of object
     * @param DataFlowDomain<T> $domain
     * @param T $initial
     * @return array<int, T>|null
     */
    public static function solve(ControlFlowGraph $graph, DataFlowDomain $domain, object $initial, ?DataFlowOptions $options = null): ?array
    {
        $options ??= new DataFlowOptions();

        if (!array_key_exists($graph->entry, $graph->vertices) || !array_key_exists($graph->exit, $graph->vertices)) {
            return null;
        }

        $worklist = new DataFlowWorklist($domain);
        $worklist->offer($graph->entry, $initial);

        while (($vertex = $worklist->take()) !== null) {
            if (!self::visit(graph: $graph, worklist: $worklist, vertex: $vertex, options: $options)) {
                return null;
            }
        }

        return $worklist->states();
    }

    /**
     * @template T of object
     * @param DataFlowWorklist<T> $worklist
     */
    private static function visit(ControlFlowGraph $graph, DataFlowWorklist $worklist, int $vertex, DataFlowOptions $options): bool
    {
        $node = $graph->vertices[$vertex] ?? null;
        $span = $node?->span() ?? Span::zero();

        $options->budget?->checkpoint($span);

        if (!$worklist->charge($options->maxSteps)) {
            return false;
        }

        foreach ($graph->successors($vertex) as $edge) {
            $options->budget?->checkpoint($span);

            if (!$worklist->charge($options->maxSteps) || !array_key_exists($edge['to'], $graph->vertices)) {
                return false;
            }

            $worklist->propagate(from: $vertex, node: $node, to: $edge['to'], edge: $edge['kind']);
        }

        return true;
    }
}
