<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Lexer;

use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;

/**
 * Resource context for lexing an embedded PHP fragment. The optional span
 * anchors cancellation diagnostics in the enclosing source. The optional
 * relative start supplies the line and byte column at the fragment offset.
 * Preconditions: the budget belongs to the current parse.
 * Thread-safety: immutable references to a parse-local budget.
 * Side effects: none on construction.
 * Example: new FragmentContext($budget, $token->span).
 * References: SPEC-003 (bounded processing); ADR-005 (streaming lexer).
 *
 * @internal
 */
final readonly class FragmentContext
{
    public function __construct(
        public ?ResourceBudget $budget,
        public ?Span $checkpointSpan = null,
        public ?Position $relativeStart = null,
    ) {}
}
