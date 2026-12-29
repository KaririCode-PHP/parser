<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Contract\DataFlowDomain;
use KaririCode\Parser\Enum\FlowEdgeKind;

/**
 * Deduplicated pending vertices and their joined input states.
 *
 * Preconditions: vertices refer to one graph and states are immutable.
 * Thread-safety: mutable, local to one solver invocation.
 * Side effects: updates pending work and facts.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Contract\DataFlowDomain;
 * use KaririCode\Parser\Core\AST\Node;
 * use KaririCode\Parser\Core\Semantic\DataFlowWorklist;
 * use KaririCode\Parser\Enum\FlowEdgeKind;
 *
 * $union = new class implements DataFlowDomain {
 *     public function transfer(?Node $node, object $input, FlowEdgeKind $edge): ?object
 *     {
 *         return $input;
 *     }
 *
 *     public function join(object $left, object $right): object
 *     {
 *         return (object) ['seen' => $left->seen + $right->seen];
 *     }
 *
 *     public function equivalent(object $left, object $right): bool
 *     {
 *         return $left->seen == $right->seen;
 *     }
 * };
 *
 * $worklist = new DataFlowWorklist($union);
 * $worklist->offer(3, (object) ['seen' => ['paid' => true]]);
 * $worklist->offer(3, (object) ['seen' => ['open' => true]]);
 * assert($worklist->take() === 3 && $worklist->take() === null);
 * assert(count($worklist->states()[3]->seen) === 2);
 * ```
 *
 * References: Kildall's worklist algorithm.
 *
 * @template T of object
 *
 * @experimental
 */
final class DataFlowWorklist
{
    /** @var array<int, T> */
    private array $states = [];

    /** @var array<int, int> */
    private array $pending = [];

    private int $head = 0;

    /** @var array<int, true> */
    private array $queued = [];

    private int $steps = 0;

    /** @param DataFlowDomain<T> $domain */
    public function __construct(private readonly DataFlowDomain $domain) {}

    public function charge(int $limit): bool
    {
        return ++$this->steps <= $limit;
    }

    /** @param T $incoming */
    public function offer(int $vertex, object $incoming): void
    {
        $previous = $this->states[$vertex] ?? null;
        if ($previous === $incoming) {
            return;
        }

        $joined = $previous === null ? $incoming : $this->domain->join($previous, $incoming);

        if ($previous !== null && $this->domain->equivalent($previous, $joined)) {
            return;
        }

        $this->states[$vertex] = $joined;

        if (!isset($this->queued[$vertex])) {
            $this->queued[$vertex] = true;
            $this->pending[] = $vertex;
        }
    }

    public function take(): ?int
    {
        if (!isset($this->pending[$this->head])) {
            return null;
        }

        $vertex = $this->pending[$this->head];
        unset($this->pending[$this->head++], $this->queued[$vertex]);

        if ($this->pending === []) {
            $this->pending = [];
            $this->head    = 0;
        }

        return $vertex;
    }

    public function propagate(int $from, ?Node $node, int $to, FlowEdgeKind $edge): void
    {
        $input = $this->states[$from] ?? null;

        if ($input === null) {
            return;
        }

        $output = $this->domain->transfer(node: $node, input: $input, edge: $edge);

        if ($output !== null) {
            $this->offer($to, $output);
        }
    }

    /** @return array<int, T> */
    public function states(): array
    {
        return $this->states;
    }
}
