<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\FunctionNode;
use KaririCode\Parser\AST\Expr\FunctionCallNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\AST\Stmt\NopNode;

/**
 * Immutable index of inferred summaries for unconditional global functions.
 *
 * Preconditions: supplied declarations are compiler-valid and loaded in the
 * analysed runtime; no replacements or ambient/destructor effects.
 * Thread-safety: immutable.
 * Side effects: none; no reflection, autoload or source execution.
 * Example: resolve an explicitly fully qualified function call.
 * References: PHP function name resolution and procedure summaries.
 */
final readonly class InferredFunctionIndex
{
    private const int MAX_FUNCTIONS = 256;

    /**
     * @param array<string, FunctionEffectSummary> $summaries
     * @param array<string, FunctionNode> $declarations
     */
    private function __construct(private array $summaries, private array $declarations = []) {}

    public static function fromGlobalBlock(BlockNode $block, bool $specialize = false): ?self
    {
        $declarations = [];

        foreach ($block->statements() as $node) {
            if ($node instanceof NopNode) {
                continue;
            }

            if (!$node instanceof FunctionNode) {
                return null;
            }

            $name = strtolower($node->name());

            if ($name === '' || isset($declarations[$name]) || count($declarations) >= self::MAX_FUNCTIONS) {
                return null;
            }

            $declarations[$name] = $node;
        }

        return new self(self::propagate($declarations), $specialize ? $declarations : []);
    }

    /**
     * Monotone, synchronous propagation from the empty summary set.
     * @param array<string, FunctionNode> $declarations
     * @return array<string, FunctionEffectSummary>
     */
    private static function propagate(array $declarations): array
    {
        $known = [];
        $graph = CallGraphBuilder::build($declarations);
        $pending = $declarations;

        for ($round = 0; $round < 16; ++$round) {
            $next = self::round($pending, $known);

            if (count($next) === count($known)) {
                return $known;
            }

            $pending = $graph === null ? $declarations : self::affected(
                declarations: $declarations,
                graph: $graph,
                changed: array_keys(array_diff_key($next, $known)),
            );
            $known = $next;
        }

        return $known;
    }

    /**
     * @param array<string, FunctionNode> $declarations
     * @param array<string, FunctionEffectSummary> $known
     * @return array<string, FunctionEffectSummary>
     */
    private static function round(array $declarations, array $known): array
    {
        $next = $known;

        foreach ($declarations as $name => $function) {
            if (isset($known[$name])) {
                continue;
            }

            $summary = AutomaticFunctionEffects::infer($function, $known);

            if ($summary !== null) {
                $next[$name] = $summary;
            }
        }

        return $next;
    }

    /**
     * @param array<string, FunctionNode> $declarations
     * @param list<string> $changed
     * @return array<string, FunctionNode>
     */
    private static function affected(array $declarations, InterproceduralCallGraph $graph, array $changed): array
    {
        $pending = [];

        foreach ($changed as $name) {
            foreach ($graph->callersOf($name) as $caller) {
                $pending[$caller] = $declarations[$caller];
            }
        }

        return $pending;
    }

    /** @param list<AbstractType> $types */
    public function resolveSpecialized(FunctionCallNode $call, array $types): ?FunctionEffectSummary
    {
        $name = TransitiveFunctionEffects::qualifiedName($call);

        if ($name === null || !isset($this->declarations[$name])) {
            return $this->resolve($call);
        }

        return (new SpecializedFunctionEffects($this->declarations, $this->summaries))->infer($name, $types) ?? $this->resolve($call);
    }

    public function resolve(FunctionCallNode $call): ?FunctionEffectSummary
    {
        $name = TransitiveFunctionEffects::qualifiedName($call);

        return $name === null ? null : $this->summaries[$name] ?? null;
    }
}
