<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `match` expression; kind() is
 * NodeKind::Match_.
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
 *     match ($status) { 200 => 'ok', default => 'error' }
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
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
