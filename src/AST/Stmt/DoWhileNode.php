<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class DoWhileNode extends Node
{
    public function __construct(
        private readonly Node $body,
        private readonly Node $condition,
        private readonly Span $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::DoWhile;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->body, $this->condition];
    }
    public function body(): Node
    {
        return $this->body;
    }
    public function condition(): Node
    {
        return $this->condition;
    }
}
