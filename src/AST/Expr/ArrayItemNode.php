<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class ArrayItemNode extends Node
{
    public function __construct(
        private readonly ?Node $key,
        private readonly Node  $value,
        private readonly bool  $unpack,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::ArrayItem;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->key !== null ? [$this->key, $this->value] : [$this->value];
    }
    public function key(): ?Node
    {
        return $this->key;
    }
    public function value(): Node
    {
        return $this->value;
    }
    public function isUnpack(): bool
    {
        return $this->unpack;
    }
}
