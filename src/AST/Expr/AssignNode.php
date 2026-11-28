<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Span;

final class AssignNode extends Node
{
    public function __construct(
        private readonly TokenKind $operator,
        private readonly Node      $target,
        private readonly Node      $value,
        private readonly Span      $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Assign;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->target, $this->value];
    }
    public function operator(): TokenKind
    {
        return $this->operator;
    }
    public function target(): Node
    {
        return $this->target;
    }
    public function value(): Node
    {
        return $this->value;
    }
}
