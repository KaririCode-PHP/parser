<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;

/**
 * Isolated bounded specialization session for scalar by-value arguments.
 *
 * Preconditions: declarations loaded, native predicates unmodified, no hidden
 * effects as required by the generic summary domain.
 * Thread-safety: one session per outer call.
 * Side effects: private active stack and shared inference budget.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\FunctionNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\SpecializedFunctionEffects;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $source = '<?php function keep(int|string $value) { return $value; }';
 * $function = (new PhpParser())->parse($source)->ast?->children()[0];
 * assert($function instanceof FunctionNode);
 * $integer = AbstractType::of(AbstractTypeKind::Integer);
 *
 * $specialization = new SpecializedFunctionEffects(['keep' => $function], known: []);
 * $summary = $specialization->infer('keep', [$integer]);
 *
 * assert($summary !== null && $summary->returnType->equivalent($integer));
 * ```
 *
 * References: context-sensitive interprocedural abstract interpretation.
 *
 * @experimental
 */
final class SpecializedFunctionEffects
{
    private const int MAX_DEPTH = 16;
    private const int MAX_ATTEMPTS = 32;

    /** @var array<string, true> */
    private array $active = [];
    private int $remaining = self::MAX_ATTEMPTS;

    /**
     * @param array<string, FunctionNode> $declarations
     * @param array<string, FunctionEffectSummary> $known
     * @param array<string, LexicalNameContext> $contexts
     */
    public function __construct(
        private readonly array $declarations,
        private readonly array $known,
        private readonly array $contexts = [],
    ) {}

    /** @param list<AbstractType> $types */
    public function infer(string $name, array $types): ?FunctionEffectSummary
    {
        if (--$this->remaining < 0 || isset($this->active[$name]) || count($this->active) >= self::MAX_DEPTH) {
            return null;
        }

        $function = $this->declarations[$name] ?? null;

        if ($function === null) {
            return null;
        }

        $frame = FunctionInferenceFrame::fromParameters($function->params(), $types);

        if ($frame === null) {
            return null;
        }

        $this->active[$name] = true;

        try {
            return AutomaticFunctionEffects::inferFrame(function: $function, frame: $frame, calls: new TransitiveFunctionEffects(known: $this->known, specialization: $this, lexical: $this->contexts[$name] ?? null));
        } finally {
            unset($this->active[$name]);
        }
    }
}
