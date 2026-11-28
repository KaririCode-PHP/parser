<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class ArrayAccessNode extends Node
{
    public function __construct(
        private readonly Node  $array,
        private readonly ?Node $index,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::ArrayAccess;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->index !== null ? [$this->array, $this->index] : [$this->array];
    }
    public function array(): Node
    {
        return $this->array;
    }
    public function index(): ?Node
    {
        return $this->index;
    }
}
