<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Symbolic value of a local during restricted function-body inference.
 *
 * Preconditions: a projection denotes the original by-value argument.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\InferredFunctionValue;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * // a local holding a copy of the first parameter, declared int
 * $copy = new InferredFunctionValue(AbstractType::of(AbstractTypeKind::Integer), argument: 0);
 *
 * assert($copy->argument === 0);
 * assert($copy->type->contains(AbstractTypeKind::Integer));
 * ```
 *
 * References: symbolic procedure summaries.
 *
 * @experimental
 */
final readonly class InferredFunctionValue
{
    public function __construct(
        public AbstractType $type,
        public ?int $argument = null,
    ) {}
}
