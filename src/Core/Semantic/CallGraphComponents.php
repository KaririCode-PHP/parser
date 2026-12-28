<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Deterministic strongly connected components of the bounded known-edge graph.
 *
 * Preconditions: adjacency lists describe at most 256 indexed vertices.
 * Thread-safety: stateless.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\CallGraphComponents;
 *
 * $outgoing = ['retry' => ['charge'], 'charge' => ['retry'], 'log' => []];
 * $incoming = ['charge' => ['retry'], 'retry' => ['charge']];
 *
 * $components = CallGraphComponents::compute($outgoing, $incoming);
 * $sizes = array_map(count(...), $components);
 * sort($sizes);
 * assert($sizes === [1, 2]);
 * ```
 *
 * References: Kosaraju's two-pass algorithm, iterative depth-first search.
 *
 * @experimental
 */
final class CallGraphComponents
{
    /**
     * @param array<string, list<string>> $outgoing
     * @param array<string, list<string>> $incoming
     * @return list<list<string>>
     */
    public static function compute(array $outgoing, array $incoming): array
    {
        $seen = [];
        $order = [];

        foreach (array_keys($outgoing) as $vertex) {
            self::visit(vertex: $vertex, edges: $outgoing, seen: $seen, order: $order);
        }

        $seen = [];
        $components = [];

        foreach (array_reverse($order) as $vertex) {
            if (isset($seen[$vertex])) {
                continue;
            }

            $component = [];
            self::visit(vertex: $vertex, edges: $incoming, seen: $seen, order: $component);
            $components[] = $component;
        }

        return $components;
    }

    /**
     * @param array<string, list<string>> $edges
     * @param array<string, true> $seen
     * @param list<string> $order
     */
    private static function visit(string $vertex, array $edges, array &$seen, array &$order): void
    {
        if (isset($seen[$vertex])) {
            return;
        }

        $seen[$vertex] = true;
        // A frame remembers the next successor to visit. Mark before pushing
        // a child so cycles and shared successors never expand twice.
        // This preserves recursive postorder with O(V) auxiliary stack space.
        $stack = [[$vertex, 0]];

        while ($stack !== []) {
            [$current, $next] = array_pop($stack);
            $target = $edges[$current][$next] ?? null;

            if ($target === null) {
                $order[] = $current;
            } else {
                $stack[] = [$current, $next + 1];

                if (!isset($seen[$target])) {
                    $seen[$target] = true;
                    $stack[] = [$target, 0];
                }
            }
        }
    }
}
