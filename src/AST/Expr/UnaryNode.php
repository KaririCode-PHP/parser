<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Span;

final class UnaryNode extends Node
{
    public function __construct(
        private readonly TokenKind $operator,
        private readonly Node      $operand,
        private readonly bool      $prefix,
        private readonly Span      $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Unary;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->operand];
    }
    public function operator(): TokenKind
    {
        return $this->operator;
    }
    public function operand(): Node
    {
        return $this->operand;
    }
    public function isPrefix(): bool
    {
        return $this->prefix;
    }
}
