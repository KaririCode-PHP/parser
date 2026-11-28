<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// `exit`, `exit()`, `exit(1)`, `die('msg')` — the operand is optional.

final class ExitNode extends Node
{
    public function __construct(
        private readonly ?Node $operand,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Exit_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->operand !== null ? [$this->operand] : [];
    }
    public function operand(): ?Node
    {
        return $this->operand;
    }
}
