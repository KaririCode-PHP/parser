<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class TernaryNode extends Node
{
    public function __construct(
        private readonly Node  $condition,
        private readonly ?Node $thenBranch,
        private readonly Node  $elseBranch,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Ternary;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return $this->thenBranch !== null
            ? [$this->condition, $this->thenBranch, $this->elseBranch]
            : [$this->condition, $this->elseBranch];
    }

    public function condition(): Node
    {
        return $this->condition;
    }
    public function thenBranch(): ?Node
    {
        return $this->thenBranch;
    }
    public function elseBranch(): Node
    {
        return $this->elseBranch;
    }
}
