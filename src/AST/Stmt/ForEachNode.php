<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class ForEachNode extends Node
{
    public function __construct(
        private readonly Node  $iterable,
        private readonly ?Node $keyVariable,
        private readonly Node  $valueVariable,
        private readonly Node  $body,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Foreach_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        $children = [$this->iterable];
        if ($this->keyVariable !== null) {
            $children[] = $this->keyVariable;
        }
        $children[] = $this->valueVariable;
        $children[] = $this->body;

        return $children;
    }

    public function iterable(): Node
    {
        return $this->iterable;
    }
    public function keyVariable(): ?Node
    {
        return $this->keyVariable;
    }
    public function valueVariable(): Node
    {
        return $this->valueVariable;
    }
    public function body(): Node
    {
        return $this->body;
    }
}
