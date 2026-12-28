<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Bounded syntactic may-call graph with explicit unresolved sites.
 *
 * Preconditions: targets refer to indexed implementations. Edges are not
 * proof of reachability, termination, purity or complete runtime effects.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\NopNode;
 * use KaririCode\Parser\Core\Semantic\CallGraphSite;
 * use KaririCode\Parser\Core\Semantic\InterproceduralCallGraph;
 * use KaririCode\Parser\ValueObject\Position;
 * use KaririCode\Parser\ValueObject\Span;
 *
 * $node = new NopNode(new Span(new Position(1, 0, 0), new Position(1, 0, 0)));
 * $graph = new InterproceduralCallGraph([
 *     'checkout' => [new CallGraphSite($node, ['total'])],
 *     'total'    => [new CallGraphSite($node, ['total'])],
 *     'export'   => [new CallGraphSite($node, [])],   // a call that could not be resolved
 * ]);
 *
 * assert($graph->callersOf('total') === ['checkout', 'total']);
 * assert($graph->isRecursive('total') && !$graph->isRecursive('checkout'));
 * assert($graph->hasUnresolved('export'));
 * ```
 *
 * References: interprocedural dependency graphs and strongly connected components.
 *
 * @experimental
 */
final readonly class InterproceduralCallGraph
{
    /** @var array<string, list<string>> */
    private array $outgoing;
    /** @var array<string, list<string>> */
    private array $incoming;

    /** @param array<string, list<CallGraphSite>> $sites */
    public function __construct(public array $sites)
    {
        $outgoing = [];
        $incoming = [];

        foreach ($sites as $caller => $calls) {
            $targets = [];

            foreach ($calls as $site) {
                foreach ($site->targets as $target) {
                    $targets[$target] = true;
                }
            }

            $outgoing[$caller] = array_keys($targets);

            foreach ($outgoing[$caller] as $target) {
                $incoming[$target][] = $caller;
            }
        }

        $this->outgoing = $outgoing;
        $this->incoming = $incoming;
    }

    /** @return list<string> */
    public function calleesOf(string $caller): array
    {
        return $this->outgoing[$caller] ?? [];
    }

    /** @return list<string> */
    public function callersOf(string $callee): array
    {
        return $this->incoming[$callee] ?? [];
    }

    public function hasUnresolved(string $caller): bool
    {
        foreach ($this->sites[$caller] ?? [] as $site) {
            if ($site->isUnresolved()) {
                return true;
            }
        }

        return false;
    }

    /** @return list<list<string>> */
    public function stronglyConnectedComponents(): array
    {
        return CallGraphComponents::compute($this->outgoing, $this->incoming);
    }

    public function isRecursive(string $caller): bool
    {
        foreach ($this->stronglyConnectedComponents() as $component) {
            if (in_array(needle: $caller, haystack: $component, strict: true)) {
                return count($component) > 1 || in_array(needle: $caller, haystack: $this->calleesOf($caller), strict: true);
            }
        }

        return false;
    }
}
