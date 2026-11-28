<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// Namespace-level constants: `const A = 1, B = 2;`

final class ConstNode extends Node
{
    /** @param array<string, Node> $constants */
    public function __construct(
        private readonly array $constants,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Const_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return array_values($this->constants);
    }
    /** @return array<string, Node> */
    public function constants(): array
    {
        return $this->constants;
    }
}
