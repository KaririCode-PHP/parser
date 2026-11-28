<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// ── Variadic Placeholder ─────────────────────────────────────────────
//
// Represents the `...` in first-class callable syntax: foo(...).
// PHP 8.1. Distinct from SpreadNode (which wraps an operand).
// Ref: wiki.php.net/rfc/first_class_callable_syntax

final class VariadicPlaceholderNode extends Node
{
    public function __construct(
        private readonly Span $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::VariadicPlaceholder;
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
}
