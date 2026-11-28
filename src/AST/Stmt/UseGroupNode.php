<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Decl\UseNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// ── Use Group ────────────────────────────────────────────────────────
//
// `use A\{B, C as D};` and `use A, B;`. Each UseNode already carries the
// fully expanded name; $prefix is kept for faithful printing.

final class UseGroupNode extends Node
{
    /** @param list<UseNode> $uses */
    public function __construct(
        private readonly string $prefix,
        private readonly array  $uses,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::UseGroup;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->uses;
    }
    public function prefix(): string
    {
        return $this->prefix;
    }
    /** @return list<UseNode> */
    public function uses(): array
    {
        return $this->uses;
    }
}
