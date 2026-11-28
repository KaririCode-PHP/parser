<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class DeclareNode extends Node
{
    /**
     * @param array<string, Node> $directives
     * @param list<Node> $statements
     */
    public function __construct(
        private readonly array $directives,
        private readonly array $statements,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Declare_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...array_values($this->directives), ...$this->statements];
    }
    /** @return array<string, Node> */ public function directives(): array
    {
        return $this->directives;
    }
    /** @return list<Node> */ public function statements(): array
    {
        return $this->statements;
    }
}
