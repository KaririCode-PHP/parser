<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class TryCatchNode extends Node
{
    /** @param list<Node> $catchClauses */
    public function __construct(
        private readonly Node  $tryBlock,
        private readonly array $catchClauses,
        private readonly ?Node $finallyBlock,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Try_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        $children = [$this->tryBlock, ...$this->catchClauses];
        if ($this->finallyBlock !== null) {
            $children[] = $this->finallyBlock;
        }

        return $children;
    }

    public function tryBlock(): Node
    {
        return $this->tryBlock;
    }
    /** @return list<Node> */
    public function catchClauses(): array
    {
        return $this->catchClauses;
    }
    public function finallyBlock(): ?Node
    {
        return $this->finallyBlock;
    }
}
