<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Conservative join of normal-return summaries of the same signature.
 *
 * Preconditions: each path summary covers its represented normal completion;
 * parameter acceptance is the same across paths.
 * Thread-safety: stateless.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\FunctionEffectSummary;
 * use KaririCode\Parser\Core\Semantic\FunctionSummaryJoin;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $returns = static fn (AbstractTypeKind $kind): FunctionEffectSummary => new FunctionEffectSummary(
 *     parameters: [],
 *     returnType: AbstractType::of($kind),
 * );
 *
 * $true = $returns(AbstractTypeKind::True_);
 * $either = FunctionSummaryJoin::merge($true, $returns(AbstractTypeKind::False_));
 *
 * assert($either !== null);
 * $boolean = AbstractType::of(AbstractTypeKind::True_, AbstractTypeKind::False_);
 * assert($either->returnType->equivalent($boolean));
 * ```
 *
 * References: join in abstract interpretation.
 *
 * @experimental
 */
final class FunctionSummaryJoin
{
    public static function merge(FunctionEffectSummary $left, FunctionEffectSummary $right): ?FunctionEffectSummary
    {
        if (count($left->parameters) !== count($right->parameters)) {
            return null;
        }

        $parameters = self::parameters($left, $right);
        $type = $left->returnType->join($right->returnType);
        $argument = $left->returnArgument === $right->returnArgument ? $left->returnArgument : null;

        if ($parameters === null || ($argument === null && !FunctionParameterEffect::scalar($type))) {
            return null;
        }

        return new FunctionEffectSummary(
            parameters: $parameters,
            returnType: $type,
            returnArgument: $argument,
            mayThrow: $left->mayThrow || $right->mayThrow,
        );
    }

    /** @return list<FunctionParameterEffect>|null */
    private static function parameters(FunctionEffectSummary $left, FunctionEffectSummary $right): ?array
    {
        $parameters = [];

        foreach ($left->parameters as $index => $parameter) {
            $merged = self::parameter($parameter, $right->parameters[$index]);

            if ($merged === null) {
                return null;
            }

            $parameters[] = $merged;
        }

        return $parameters;
    }

    private static function parameter(FunctionParameterEffect $left, FunctionParameterEffect $right): ?FunctionParameterEffect
    {
        if (!$left->accepted->equivalent($right->accepted) || $left->exposes !== $right->exposes) {
            return null;
        }

        if ($left->replacement === null || $right->replacement === null) {
            return $left->replacement === $right->replacement ? $left : null;
        }

        return new FunctionParameterEffect(
            accepted: $left->accepted,
            replacement: $left->replacement->join($right->replacement),
            exposes: $left->exposes,
        );
    }
}
