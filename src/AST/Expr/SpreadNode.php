<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class SpreadNode extends Node
{
    public function __construct(
        private readonly Node $operand,
        private readonly Span $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Spread;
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
    public function operand(): Node
    {
        return $this->operand;
    }
}
