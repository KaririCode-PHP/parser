<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Certified complete normal-return summary of a direct function call.
 *
 * Preconditions: no unlisted effects, coercion, reference retention, callbacks,
 * or ambient writes. Argument projection returns the pre-call by-value value,
 * never a reference. mayThrow=false certifies no exceptional completion.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\FunctionEffectSummary;
 * use KaririCode\Parser\Core\Semantic\FunctionParameterEffect;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $integer = AbstractType::of(AbstractTypeKind::Integer);
 * $summary = new FunctionEffectSummary(
 *     parameters: [new FunctionParameterEffect($integer)],
 *     returnType: $integer,
 *     returnArgument: 0,   // the function returns its first argument unchanged
 *     mayThrow: false,
 * );
 *
 * assert($summary->returnArgument === 0 && !$summary->mayThrow);
 * ```
 *
 * References: abstract interpretation and compositional procedure summaries.
 *
 * @experimental
 */
final readonly class FunctionEffectSummary
{
    private const int MAX_PARAMETERS = 16;

    /** @param list<FunctionParameterEffect> $parameters */
    public function __construct(
        public array $parameters,
        public AbstractType $returnType,
        public ?int $returnArgument = null,
        public bool $mayThrow = true,
    ) {
        if (!array_is_list($parameters) || count($parameters) > self::MAX_PARAMETERS) {
            throw new \InvalidArgumentException('Unsupported parameter list');
        }

        if ($returnArgument === null) {
            if (!FunctionParameterEffect::scalar($returnType)) {
                throw new \InvalidArgumentException('Scalar return required without an argument projection');
            }

            return;
        }

        $parameter = $parameters[$returnArgument] ?? null;

        if ($parameter === null || $parameter->replacement !== null || $returnType->isBottom()) {
            throw new \InvalidArgumentException('Invalid return argument projection');
        }
    }
}
