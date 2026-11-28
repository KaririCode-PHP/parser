<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class SwitchNode extends Node
{
    /** @param list<SwitchCaseNode> $cases */
    public function __construct(
        private readonly Node  $discriminant,
        private readonly array $cases,
        private readonly Span  $nodeSpan,
    ) {}

    public function kind(): NodeKind { return NodeKind::Switch_; }
    public function span(): Span { return $this->nodeSpan; }
    public function children(): array { return [$this->discriminant, ...$this->cases]; }
    public function discriminant(): Node { return $this->discriminant; }
    /** @return list<SwitchCaseNode> */ public function cases(): array { return $this->cases; }
}
