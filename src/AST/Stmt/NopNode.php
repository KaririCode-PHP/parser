<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class NopNode extends Node
{
    public function __construct(
        private readonly Span $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Nop;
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
