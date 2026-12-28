<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\NopNode;

/**
 * Immutable index of inferred summaries for unconditional global functions.
 *
 * Preconditions: supplied declarations are compiler-valid and loaded in the
 * analysed runtime; no replacements or ambient/destructor effects.
 * Thread-safety: immutable.
 * Side effects: none; no reflection, autoload or source execution.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\InferredFunctionIndex;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $source = '<?php function paid(): bool { return true; } \paid();';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $call = $ast->children()[1]->children()[0];
 * assert($call instanceof FunctionCallNode);
 *
 * $summary = InferredFunctionIndex::fromUnit($ast)?->resolve($call);
 *
 * assert($summary?->returnType->equivalent(AbstractType::of(AbstractTypeKind::True_)) === true);
 * ```
 *
 * References: PHP function name resolution and procedure summaries.
 *
 * @experimental
 */
final readonly class InferredFunctionIndex
{
    private const int MAX_FUNCTIONS = 256;

    /**
     * @param array<string, FunctionEffectSummary> $summaries
     * @param array<string, FunctionNode> $declarations
     * @param array<string, LexicalNameContext> $contexts
     * @param array<string, AbstractType> $predicateContracts
     */
    private function __construct(
        private array $summaries,
        private array $declarations = [],
        private array $contexts = [],
        private ?LexicalContextIndex $lexical = null,
        private array $predicateContracts = [],
    ) {}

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

        return new self(summaries: self::propagate($declarations), declarations: $specialize ? $declarations : [], predicateContracts: self::predicates($declarations));
    }

    /**
     * The same original AST must be used for lexical call resolution.
     * Unknown namespace fallback remains conservative.
     */
    public static function fromUnit(BlockNode $unit, bool $specialize = false): ?self
    {
        $lexical = LexicalContextIndex::fromBlock($unit);

        if ($lexical === null) {
            return null;
        }

        $declarations = [];
        $contexts = [];

        foreach ($lexical->callables as $name => $callable) {
            if ($callable->node instanceof FunctionNode && $callable->lexical !== null) {
                $declarations[$name] = $callable->node;
                $contexts[$name] = $callable->lexical;
            }
        }

        return new self(
            summaries: self::propagate($declarations, $contexts),
            declarations: $specialize ? $declarations : [],
            contexts: $contexts,
            lexical: $lexical,
            predicateContracts: self::predicates($declarations),
        );
    }

    /**
     * Monotone, synchronous propagation from the empty summary set.
     * @param array<string, FunctionNode> $declarations
     * @param array<string, LexicalNameContext> $contexts
     * @return array<string, FunctionEffectSummary>
     */
    private static function propagate(array $declarations, array $contexts = []): array
    {
        $known = [];
        $graph = $contexts === [] ? CallGraphBuilder::build($declarations) : null;
        $pending = $declarations;

        for ($round = 0; $round < 16; ++$round) {
            $next = self::round(declarations: $pending, known: $known, contexts: $contexts);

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
     * @param array<string, LexicalNameContext> $contexts
     * @return array<string, FunctionEffectSummary>
     */
    private static function round(array $declarations, array $known, array $contexts): array
    {
        $next = $known;

        foreach ($declarations as $name => $function) {
            if (isset($known[$name])) {
                continue;
            }

            $frame = FunctionInferenceFrame::fromParameters($function->params());
            $summary = $frame === null ? null : AutomaticFunctionEffects::inferFrame(
                function: $function,
                frame: $frame,
                calls: new TransitiveFunctionEffects(known: $known, lexical: $contexts[$name] ?? null),
            );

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

    /**
     * @param array<string, FunctionNode> $declarations
     * @return array<string, AbstractType>
     */
    private static function predicates(array $declarations): array
    {
        $contracts = [];

        foreach ($declarations as $name => $function) {
            $constraint = FunctionPredicateContracts::infer($function);

            if ($constraint !== null) {
                $contracts[$name] = $constraint;
            }
        }

        return $contracts;
    }

    public function predicateConstraint(FunctionCallNode $call): ?AbstractType
    {
        $name = LexicalFunctionResolver::resolve($call, $this->lexical?->scopeOf($call)?->names);

        return $name === null ? null : $this->predicateContracts[$name] ?? null;
    }

    /** @param list<AbstractType> $types */
    public function resolveSpecialized(FunctionCallNode $call, array $types): ?FunctionEffectSummary
    {
        $name = LexicalFunctionResolver::resolve($call, $this->lexical?->scopeOf($call)?->names);

        if ($name === null || !isset($this->declarations[$name])) {
            return $this->resolve($call);
        }

        return (new SpecializedFunctionEffects(declarations: $this->declarations, known: $this->summaries, contexts: $this->contexts))->infer($name, $types) ?? $this->resolve($call);
    }

    public function resolve(FunctionCallNode $call): ?FunctionEffectSummary
    {
        $name = LexicalFunctionResolver::resolve($call, $this->lexical?->scopeOf($call)?->names);

        return $name === null ? null : $this->summaries[$name] ?? null;
    }
}
