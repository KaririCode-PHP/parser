<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class FunctionCallNode extends Node
{
    /** @param list<Node> $arguments */
    public function __construct(
        private readonly Node  $callee,
        private readonly array $arguments,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::FunctionCall;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->callee, ...$this->arguments];
    }
    public function callee(): Node
    {
        return $this->callee;
    }
    /** @return list<Node> */
    public function arguments(): array
    {
        return $this->arguments;
    }
}
