<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Span;

final class IncludeNode extends Node
{
    public function __construct(
        private readonly TokenKind $includeKind,
        private readonly Node      $expression,
        private readonly Span      $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Include_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->expression];
    }
    public function includeKind(): TokenKind
    {
        return $this->includeKind;
    }
    public function expression(): Node
    {
        return $this->expression;
    }
}
