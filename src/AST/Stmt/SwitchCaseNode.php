<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class SwitchCaseNode extends Node
{
    /** @param list<Node> $body */
    public function __construct(
        private readonly ?Node $test,
        private readonly array $body,
        private readonly Span  $nodeSpan,
    ) {}

    public function kind(): NodeKind { return NodeKind::SwitchCase; }
    public function span(): Span { return $this->nodeSpan; }
    public function children(): array { return $this->test !== null ? [$this->test, ...$this->body] : [...$this->body]; }
    public function isDefault(): bool { return $this->test === null; }
    public function test(): ?Node { return $this->test; }
    /** @return list<Node> */ public function body(): array { return $this->body; }
}
