<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Node;

/**
 * Composes known nonthrowing summaries in a symbolic function frame.
 *
 * Preconditions: certified loaded global identities, no ambient/destructor
 * effects; reference writes are unconditional and do not retain aliases.
 * Thread-safety: immutable configuration.
 * Side effects: none; never executes source.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\FunctionNode;
 * use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\FunctionEffectSummary;
 * use KaririCode\Parser\Core\Semantic\FunctionInferenceFrame;
 * use KaririCode\Parser\Core\Semantic\FunctionParameterEffect;
 * use KaririCode\Parser\Core\Semantic\TransitiveFunctionEffects;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $source = '<?php function f(int $id) { \keep($id); }';
 * $function = (new PhpParser())->parse($source)->ast?->children()[0];
 * assert($function instanceof FunctionNode);
 * $call = $function->body()?->children()[0]->children()[0];
 * $frame = FunctionInferenceFrame::fromParameters($function->params());
 * assert($call instanceof FunctionCallNode && $frame !== null);
 * $integer = AbstractType::of(AbstractTypeKind::Integer);
 * $keep = new FunctionEffectSummary([new FunctionParameterEffect($integer)], $integer, 0, false);
 *
 * $effects = new TransitiveFunctionEffects(known: ['keep' => $keep]);
 * $evaluated = $effects->evaluate($call, $frame);
 *
 * assert(TransitiveFunctionEffects::qualifiedName($call) === 'keep');
 * assert($evaluated !== null && $evaluated[1]->argument === 0);   // still the parameter of f
 * ```
 *
 * References: compositional abstract interpretation and procedure summaries.
 *
 * @experimental
 */
final readonly class TransitiveFunctionEffects
{
    /** @param array<string, FunctionEffectSummary> $known */
    public function __construct(
        private array $known,
        private ?SpecializedFunctionEffects $specialization = null,
        private ?LexicalNameContext $lexical = null,
    ) {}

    public function specializes(): bool
    {
        return $this->specialization !== null;
    }

    public static function qualifiedName(FunctionCallNode $call): ?string
    {
        $callee = $call->callee();

        if (!$callee instanceof NameNode || $callee->attribute('parenthesized') === true) {
            return null;
        }

        $name = $callee->name();

        return str_starts_with($name, '\\') ? strtolower(substr($name, 1)) : null;
    }

    /** @return array{FunctionInferenceFrame, InferredFunctionValue}|null */
    public function evaluate(?Node $node, FunctionInferenceFrame $frame): ?array
    {
        if ($node instanceof FunctionCallNode) {
            return $this->call($node, $frame);
        }

        $value = $frame->value($node);

        return $value === null ? null : [$frame, $value];
    }

    /** @return array{FunctionInferenceFrame, InferredFunctionValue}|null */
    private function call(FunctionCallNode $call, FunctionInferenceFrame $frame): ?array
    {
        $name = LexicalFunctionResolver::resolve($call, $this->lexical);
        $summary = $name === null ? null : $this->summary(name: $name, call: $call, frame: $frame);

        if ($summary === null || $summary->mayThrow || count($summary->parameters) !== count($call->arguments())) {
            return null;
        }

        $arguments = self::capture(call: $call, frame: $frame, summary: $summary);

        if ($arguments === null) {
            return null;
        }

        $value = self::returned($summary, $arguments);

        if ($value === null) {
            return null;
        }

        $updated = self::apply(frame: $frame, summary: $summary, arguments: $arguments);

        return $updated === null ? null : [$updated, $value];
    }

    private function summary(string $name, FunctionCallNode $call, FunctionInferenceFrame $frame): ?FunctionEffectSummary
    {
        if ($this->specialization === null) {
            return $this->known[$name] ?? null;
        }

        $types = [];

        foreach ($call->arguments() as $argument) {
            $value = $frame->value($argument);

            if ($value === null || !FunctionParameterEffect::scalar($value->type)) {
                return $this->known[$name] ?? null;
            }

            $types[] = $value->type;
        }

        return $this->specialization->infer($name, $types) ?? $this->known[$name] ?? null;
    }

    /** @return list<SymbolicCallArgument>|null */
    private static function capture(FunctionCallNode $call, FunctionInferenceFrame $frame, FunctionEffectSummary $summary): ?array
    {
        $arguments = [];
        $seen = [];

        foreach ($call->arguments() as $index => $node) {
            $parameter = $summary->parameters[$index];
            $argument = self::argument(node: $node, frame: $frame, parameter: $parameter);

            if ($argument === null || !self::record(argument: $argument, parameter: $parameter, seen: $seen)) {
                return null;
            }

            $arguments[] = $argument;
        }

        return $arguments;
    }

    private static function argument(Node $node, FunctionInferenceFrame $frame, FunctionParameterEffect $parameter): ?SymbolicCallArgument
    {
        $value = $frame->value($node);
        $name = PhpExpressionTypes::localName($node);

        if ($value === null || $parameter->exposes || !$value->type->isSubtypeOf($parameter->accepted)) {
            return null;
        }

        if ($parameter->replacement !== null && ($name === null || !FunctionParameterEffect::scalar($value->type))) {
            return null;
        }

        return new SymbolicCallArgument($value, $name);
    }

    /** @param array<string, bool> $seen */
    private static function record(SymbolicCallArgument $argument, FunctionParameterEffect $parameter, array &$seen): bool
    {
        $name = $argument->local;

        if ($name === null) {
            return true;
        }

        $writes = $parameter->replacement !== null;

        if (isset($seen[$name]) && ($seen[$name] || $writes)) {
            return false;
        }

        $seen[$name] = $writes;

        return true;
    }

    /** @param list<SymbolicCallArgument> $arguments */
    private static function returned(FunctionEffectSummary $summary, array $arguments): ?InferredFunctionValue
    {
        if ($summary->returnArgument === null) {
            return new InferredFunctionValue($summary->returnType);
        }

        $argument = $arguments[$summary->returnArgument] ?? null;

        return $argument !== null && $argument->value->type->isSubtypeOf($summary->returnType) ? $argument->value : null;
    }

    /** @param list<SymbolicCallArgument> $arguments */
    private static function apply(FunctionInferenceFrame $frame, FunctionEffectSummary $summary, array $arguments): ?FunctionInferenceFrame
    {
        foreach ($summary->parameters as $index => $parameter) {
            if ($parameter->replacement === null) {
                continue;
            }

            $name = $arguments[$index]->local;
            $frame = $name === null ? null : $frame->assign($name, new InferredFunctionValue($parameter->replacement));

            if ($frame === null) {
                return null;
            }
        }

        return $frame;
    }
}
