<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// A null item marks a skipped position in destructuring: `[, $b] = $a`.

final class ArrayLiteralNode extends Node
{
    /** @param list<ArrayItemNode|null> $items */
    public function __construct(
        private readonly array $items,
        private readonly Span  $nodeSpan,
        private readonly bool  $longSyntax = false,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::ArrayLiteral;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return array_values(array_filter($this->items, static fn(?ArrayItemNode $i): bool => $i !== null));
    }
    /** @return list<ArrayItemNode|null> */
    public function items(): array
    {
        return $this->items;
    }
    public function isLongSyntax(): bool
    {
        return $this->longSyntax;
    }
}
