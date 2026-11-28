<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class EmptyNode extends Node
{
    public function __construct(
        private readonly Node $expression,
        private readonly Span $nodeSpan,
    ) {}

    public function kind(): NodeKind { return NodeKind::Empty_; }
    public function span(): Span { return $this->nodeSpan; }
    public function children(): array { return [$this->expression]; }
    public function expression(): Node { return $this->expression; }
}
