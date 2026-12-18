<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser;

/**
 * Internal control-flow signal used to unwind a parse after a resource
 * diagnostic has been recorded. It never leaves PhpParser::parse().
 *
 * Preconditions: raised only by ResourceBudget after recording the limit.
 *
 * Thread-safety: one instance per abort.
 *
 * Side effects: unwinds the active parse frames.
 *
 * Example:
 *
 *     throw ResourceExhausted::abort();
 *
 * References: SPEC-003; ARFA 1.3 P5: resource failures are diagnostics.
 *
 * @internal
 */
final class ResourceExhausted extends \RuntimeException
{
    private function __construct()
    {
        parent::__construct('Parse resource budget exhausted');
    }

    public static function abort(): self
    {
        return new self();
    }
}
