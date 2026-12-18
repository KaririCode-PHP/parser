<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Captured symbolic operand and its optional local storage identity.
 *
 * Preconditions: value is captured before any callee effect is applied.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: a scalar local passed by reference to a helper.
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
