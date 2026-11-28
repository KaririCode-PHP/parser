<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Span;

final class BinaryNode extends Node
{
    public function __construct(
        private readonly TokenKind $operator,
        private readonly Node      $left,
        private readonly Node      $right,
        private readonly Span      $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Binary;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->left, $this->right];
    }
    public function operator(): TokenKind
    {
        return $this->operator;
    }
    public function left(): Node
    {
        return $this->left;
    }
    public function right(): Node
    {
        return $this->right;
    }
}
