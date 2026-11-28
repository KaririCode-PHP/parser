<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class CatchNode extends Node
{
    /** @param list<Node> $types */
    public function __construct(
        private readonly array   $types,
        private readonly ?string $variable,
        private readonly Node    $body,
        private readonly Span    $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Catch_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->types, $this->body];
    }
    /** @return list<Node> */ public function types(): array
    {
        return $this->types;
    }
    public function variable(): ?string
    {
        return $this->variable;
    }
    public function body(): Node
    {
        return $this->body;
    }
}
