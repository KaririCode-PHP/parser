<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class EchoNode extends Node
{
    /** @param list<Node> $expressions */
    public function __construct(
        private readonly array $expressions,
        private readonly Span  $nodeSpan,
    ) {}

    public function kind(): NodeKind { return NodeKind::Echo_; }
    public function span(): Span { return $this->nodeSpan; }
    public function children(): array { return $this->expressions; }
    /** @return list<Node> */
    public function expressions(): array { return $this->expressions; }
}
