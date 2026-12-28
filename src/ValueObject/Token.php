<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

use KaririCode\Parser\Enum\TokenKind;

/**
 * Carries one lexeme with its kind and span.
 *
 * Preconditions: produced by PhpLexer; the lexeme is the exact source text.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Enum\TokenKind;
 * use KaririCode\Parser\ValueObject\Position;
 * use KaririCode\Parser\ValueObject\Span;
 * use KaririCode\Parser\ValueObject\Token;
 *
 * $position = new Position(1, 0, 0);
 * $token = new Token(TokenKind::PlusAssign, '+=', new Span($position, $position));
 *
 * assert($token->isOneOf(TokenKind::Assign, TokenKind::PlusAssign));
 * assert(!$token->is(TokenKind::Assign));
 * ```
 *
 * References: ADR-005 (lexer); ADR-008 §5. ARFA 1.3 P2: the unit of the
 * token stream.
 *
 * @api
 */
final readonly class Token
{
    public function __construct(
        public TokenKind $kind,
        public string    $lexeme,
        public Span      $span,
    ) {}

    // ── GAP-4c: foreach replaces in_array (ADR-008 §5) ───────────────────
    public function isOneOf(TokenKind ...$kinds): bool
    {
        foreach ($kinds as $kind) {
            if ($this->kind === $kind) {
                return true;
            }
        }

        return false;
    }

    public function is(TokenKind $kind): bool
    {
        return $this->kind === $kind;
    }
}
