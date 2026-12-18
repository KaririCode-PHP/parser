<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PassKind;

/**
 * Carries the outcome of one parse(): the tree, with ErrorNodes where
 * recovery stepped in, every diagnostic, and the milliseconds each pass took.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable; the DiagnosticBag is the parse's own and is not
 * written after parse() returns.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $result = $parser->parse($source);
 *     $failed = $result->hasErrors();
 *     $lexMs  = $result->timing(PassKind::Lex);
 *
 * References: SPEC-003 §P5. ARFA 1.3 P5: per-pass timings.
 *
 * @api
 */
final readonly class ParseResult
{
    /** @param array<string, float> $passTimings */
    public function __construct(
        public ?Node         $ast,
        public DiagnosticBag $diagnostics,
        public array         $passTimings = [],
    ) {}

    public function hasErrors(): bool
    {
        return $this->diagnostics->errors() !== [];
    }

    public function timing(PassKind $pass): float
    {
        return $this->passTimings[$pass->name] ?? 0.0;
    }
}
