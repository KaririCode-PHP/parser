<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST;

use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Span;

// ── Error Node ───────────────────────────────────────────────────────
//
// ADR-002 (Decision, phase 3). Inserted at parse failure points to preserve
// AST round-tripping for LSP "format-as-you-type" and rename.

/**
 * The syntax-tree node for a span the parser could not parse: it keeps the
 * diagnostic code, the message and what was expected, so the tree stays
 * whole for tooling; kind() is NodeKind::Error.
 *
 * Preconditions: built by the parser from a span of source; its children
 * are nodes of the same tree.
 *
 * Thread-safety: immutable; withAttribute() returns an annotated copy.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\ErrorNode;
 * use KaririCode\Parser\Core\AST\Expr\AssignNode;
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $result = (new PhpParser())->parse('<?php $total = ;');
 * $assignment = $result->ast?->children()[0]->children()[0];
 * assert($assignment instanceof AssignNode);
 *
 * $error = $assignment->value();
 * assert($error instanceof ErrorNode && $error->code() === DiagnosticCode::UNEXPECTED_TOKEN);
 * ```
 *
 * References: ADR-002. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ErrorNode extends Node
{
    /**
     * @param list<TokenKind> $expected token kinds the parser expected
     */
    public function __construct(
        private readonly Span  $nodeSpan,
        private readonly string $message,
        private readonly int    $code,
        private readonly array  $expected = [],
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Error;
    }

    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return [];
    }

    public function message(): string
    {
        return $this->message;
    }

    public function code(): int
    {
        return $this->code;
    }

    /** @return list<TokenKind> */
    public function expected(): array
    {
        return $this->expected;
    }
}
