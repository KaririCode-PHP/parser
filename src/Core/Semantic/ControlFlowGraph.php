<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\FlowEdgeKind;

/**
 * Immutable statement-level graph with explicit entry and exit.
 *
 * Preconditions: produced by ControlFlowBuilder for a supported block.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
 * use KaririCode\Parser\Enum\FlowEdgeKind;
 *
 * $graph = new ControlFlowGraph(
 *     entry: 0,
 *     exit: 1,
 *     vertices: [0 => null, 1 => null, 2 => null],
 *     edges: [0 => [['to' => 1, 'kind' => FlowEdgeKind::Next]]],
 * );
 *
 * assert($graph->successors(0)[0]['to'] === 1);
 * assert(!in_array(2, $graph->reachable(), true));
 * ```
 *
 * References: structured control-flow graphs.
 *
 * @experimental
 */
final readonly class ControlFlowGraph
{
    /**
     * @param list<Node|null> $vertices
     * @param array<int, list<array{to: int, kind: FlowEdgeKind}>> $edges
     */
    public function __construct(
        public int $entry,
        public int $exit,
        public array $vertices,
        public array $edges,
    ) {}

    /** @return list<array{to: int, kind: FlowEdgeKind}> */
    public function successors(int $vertex): array
    {
        return $this->edges[$vertex] ?? [];
    }

    /** @return list<int> */
    public function reachable(): array
    {
        $seen = [];
        $pending = [$this->entry];

        while ($pending !== []) {
            $vertex = array_pop($pending);

            if (isset($seen[$vertex])) {
                continue;
            }

            $seen[$vertex] = true;
            foreach ($this->successors($vertex) as $edge) {
                if (!isset($seen[$edge['to']])) {
                    $pending[] = $edge['to'];
                }
            }
        }

        return array_keys($seen);
    }
}
