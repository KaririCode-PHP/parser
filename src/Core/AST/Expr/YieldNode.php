<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `yield` or `yield from`, with an optional key;
 * kind() is NodeKind::Yield_ or NodeKind::YieldFrom.
 *
 * Preconditions: built by the parser from a span of source; its children
 * are nodes of the same tree.
 *
 * Thread-safety: immutable; withAttribute() returns an annotated copy.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     yield $id => $row
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class YieldNode extends Node
{
    public function __construct(
        private readonly ?Node $key,
        private readonly ?Node $value,
        private readonly bool  $isFrom,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return $this->isFrom ? NodeKind::YieldFrom : NodeKind::Yield_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return array_values(array_filter([$this->key, $this->value], static fn(?Node $n): bool => $n !== null));
    }
    public function key(): ?Node
    {
        return $this->key;
    }
    public function value(): ?Node
    {
        return $this->value;
    }
    public function isFrom(): bool
    {
        return $this->isFrom;
    }
}
