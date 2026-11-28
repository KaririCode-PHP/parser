<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class IfNode extends Node
{
    /** @param list<Node> $elseIfClauses */
    public function __construct(
        private readonly Node  $condition,
        private readonly Node  $thenBranch,
        private readonly array $elseIfClauses,
        private readonly ?Node $elseBranch,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::If_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        $children = [$this->condition, $this->thenBranch, ...$this->elseIfClauses];
        if ($this->elseBranch !== null) {
            $children[] = $this->elseBranch;
        }

        return $children;
    }

    public function condition(): Node
    {
        return $this->condition;
    }
    public function thenBranch(): Node
    {
        return $this->thenBranch;
    }
    /** @return list<Node> */
    public function elseIfClauses(): array
    {
        return $this->elseIfClauses;
    }
    public function elseBranch(): ?Node
    {
        return $this->elseBranch;
    }
}
