<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Captured symbolic operand and its optional local storage identity.
 *
 * Preconditions: value is captured before any callee effect is applied.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\InferredFunctionValue;
 * use KaririCode\Parser\Core\Semantic\SymbolicCallArgument;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $integer = new InferredFunctionValue(AbstractType::of(AbstractTypeKind::Integer));
 *
 * $argument = new SymbolicCallArgument(value: $integer, local: '$attempts');
 *
 * assert($argument->local === '$attempts');   // the slot a by-reference helper writes to
 * assert($argument->value->type->contains(AbstractTypeKind::Integer));
 * ```
 *
 * References: symbolic call-by-value and reference composition.
 *
 * @experimental
 */
final readonly class SymbolicCallArgument
{
    public function __construct(
        public InferredFunctionValue $value,
        public ?string $local,
    ) {}
}
