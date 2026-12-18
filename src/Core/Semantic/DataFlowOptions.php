<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\Parser\ResourceBudget;

/**
 * Bounds one forward analysis; non-positive limits allow no work.
 *
 * Preconditions: a shared budget, if supplied, belongs to this parse.
 * Thread-safety: immutable configuration; budget is parse-local.
 * Side effects: none.
 * Example: new DataFlowOptions(maxSteps: 1000).
 * References: bounded fixed-point iteration.
 *
 * @experimental
 */
final readonly class DataFlowOptions
{
    public function __construct(
        public int $maxSteps = 100000,
        public ?ResourceBudget $budget = null,
    ) {}
}
