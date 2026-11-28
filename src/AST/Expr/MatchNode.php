<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class MatchNode extends Node
{
    /** @param list<MatchArmNode> $arms */
    public function __construct(
        private readonly Node  $subject,
        private readonly array $arms,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Match_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->subject, ...$this->arms];
    }
    public function subject(): Node
    {
        return $this->subject;
    }
    /** @return list<MatchArmNode> */ public function arms(): array
    {
        return $this->arms;
    }
}
