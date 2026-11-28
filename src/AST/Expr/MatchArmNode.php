<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class MatchArmNode extends Node
{
    /** @param list<Node> $conditions empty = default arm */
    public function __construct(
        private readonly array $conditions,
        private readonly Node  $body,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::MatchArm;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->conditions, $this->body];
    }
    public function isDefault(): bool
    {
        return $this->conditions === [];
    }
    /** @return list<Node> */ public function conditions(): array
    {
        return $this->conditions;
    }
    public function body(): Node
    {
        return $this->body;
    }
}
