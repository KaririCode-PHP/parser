<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Symbolic value of a local during restricted function-body inference.
 *
 * Preconditions: a projection denotes the original by-value argument.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: a local copy of parameter zero.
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
