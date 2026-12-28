<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;

/**
 * Immutable symbolic locals and initial parameter facts for one inference.
 *
 * Preconditions: only simple local slots; no reference retention or ambient
 * effects. Reference parameters must be unconditionally replaced by scalars.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\FunctionNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\FunctionInferenceFrame;
 *
 * $ast = (new PhpParser())->parse('<?php function id(int $orderId) { return $orderId; }')->ast;
 * $function = $ast?->children()[0];
 * assert($function instanceof FunctionNode);
 *
 * $frame = FunctionInferenceFrame::fromParameters($function->params());
 * $value = $frame?->value($function->children()[1]->children()[0]->children()[0]);
 *
 * assert($value !== null && $value->argument === 0);
 * assert($frame->summary($value)?->returnArgument === 0);
 * ```
 *
 * References: symbolic execution of straight-line code.
 *
 * @experimental
 */
final readonly class FunctionInferenceFrame
{
    private const int MAX_LOCALS = 64;

    /**
     * @param array<string, InferredFunctionValue> $locals
     * @param list<FunctionParameterEffect> $parameters
     * @param array<string, int> $references
     */
    private function __construct(
        private array $locals,
        private array $parameters,
        private array $references,
    ) {}

    /**
     * @param list<ParamNode> $params
     * @param list<AbstractType>|null $actual
     */
    public static function fromParameters(array $params, ?array $actual = null): ?self
    {
        if (count($params) > 16 || ($actual !== null && count($params) !== count($actual))) {
            return null;
        }

        $locals = [];
        $parameters = [];
        $references = [];

        foreach ($params as $index => $param) {
            $name = '$' . $param->name();
            $type = self::entryType($param, $actual[$index] ?? null);

            if ($type === null || isset($locals[$name])) {
                return null;
            }

            $parameters[] = new FunctionParameterEffect($type);
            $locals[$name] = new InferredFunctionValue($type, $param->isByRef() ? null : $index);

            if ($param->isByRef()) {
                $references[$name] = $index;
            }
        }

        return new self(locals: $locals, parameters: $parameters, references: $references);
    }

    private static function entryType(ParamNode $param, ?AbstractType $actual): ?AbstractType
    {
        $declared = self::parameterType($param);

        if ($actual === null) {
            return $declared;
        }

        return $declared !== null && !$param->isByRef() && FunctionParameterEffect::scalar($actual)
            && $actual->isSubtypeOf($declared) ? $actual : null;
    }

    public function predicateEnvironment(): TypeEnvironment
    {
        $environment = TypeEnvironment::empty();

        foreach ($this->locals as $name => $value) {
            $environment = $environment->assign($name, $value->type);
        }

        return $environment;
    }

    public function withPredicateEnvironment(TypeEnvironment $environment): self
    {
        $locals = [];

        foreach ($this->locals as $name => $value) {
            $locals[$name] = new InferredFunctionValue($environment->typeOf($name), $value->argument);
        }

        return new self(locals: $locals, parameters: $this->parameters, references: $this->references);
    }

    private static function parameterType(ParamNode $param): ?AbstractType
    {
        if ($param->isVariadic() || $param->default_() !== null || $param->isPromoted() || $param->hooks() !== []) {
            return null;
        }

        $type = FunctionSignatureTypes::resolve($param->type());

        if ($type === null || !$param->isByRef()) {
            return $type;
        }

        $scalar = $type->meet(FunctionSignatureTypes::scalarValues());

        return $scalar->isBottom() ? null : $scalar;
    }

    public function value(?Node $node): ?InferredFunctionValue
    {
        if ($node === null) {
            return new InferredFunctionValue(AbstractType::of(Kind::Null_));
        }

        $name = PhpExpressionTypes::localName($node);

        if ($name !== null) {
            return $this->locals[$name] ?? null;
        }

        if (!$node instanceof Expr\LiteralNode) {
            return null;
        }

        $type = (new PhpExpressionTypes())->evaluate($node, TypeEnvironment::empty());

        return FunctionParameterEffect::scalar($type) ? new InferredFunctionValue($type) : null;
    }

    public function assign(string $name, InferredFunctionValue $value): ?self
    {
        if (!isset($this->locals[$name]) && count($this->locals) >= self::MAX_LOCALS) {
            return null;
        }

        $parameters = $this->parameters;
        $index = $this->references[$name] ?? null;

        if ($index !== null) {
            if ($value->argument !== null || !FunctionParameterEffect::scalar($value->type)) {
                return null;
            }

            $parameters = $this->replacedParameters($index, $value->type);
        }

        $locals = $this->locals;
        $locals[$name] = $value;

        return new self(locals: $locals, parameters: $parameters, references: $this->references);
    }

    /** @return list<FunctionParameterEffect> */
    private function replacedParameters(int $index, AbstractType $type): array
    {
        $parameters = [];

        foreach ($this->parameters as $position => $parameter) {
            $parameters[] = $position === $index ? new FunctionParameterEffect($parameter->accepted, $type) : $parameter;
        }

        return $parameters;
    }

    public function summary(InferredFunctionValue $value): ?FunctionEffectSummary
    {
        return $this->summarize($value, false);
    }

    /**
     * On an unchanged reference path, the accepted scalar type bounds the
     * final value. This loses precision but does not assert a concrete write.
     */
    public function pathSummary(InferredFunctionValue $value): ?FunctionEffectSummary
    {
        return $this->summarize($value, true);
    }

    private function summarize(InferredFunctionValue $value, bool $allowUnchanged): ?FunctionEffectSummary
    {
        $parameters = $this->finalParameters($allowUnchanged);

        if ($parameters === null) {
            return null;
        }

        if ($value->argument === null && !FunctionParameterEffect::scalar($value->type)) {
            return null;
        }

        return new FunctionEffectSummary(
            parameters: $parameters,
            returnType: $value->type,
            returnArgument: $value->argument,
            mayThrow: false,
        );
    }

    /** @return list<FunctionParameterEffect>|null */
    private function finalParameters(bool $allowUnchanged): ?array
    {
        $references = array_flip($this->references);
        $parameters = [];

        foreach ($this->parameters as $index => $parameter) {
            if (isset($references[$index]) && $parameter->replacement === null) {
                if (!$allowUnchanged) {
                    return null;
                }

                $parameter = new FunctionParameterEffect($parameter->accepted, $parameter->accepted);
            }

            $parameters[] = $parameter;
        }

        return $parameters;
    }
}
