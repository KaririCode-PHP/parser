<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST;

use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Span;

// ── Error Node ───────────────────────────────────────────────────────
//
// ADR-002 §4 Phase 3. Inserted at parse failure points to preserve
// AST round-tripping for LSP "format-as-you-type" and rename.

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
