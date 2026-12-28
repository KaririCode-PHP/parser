<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for one arm of a match: its conditions, or default,
 * and its result; kind() is NodeKind::MatchArm.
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
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\MatchArmNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php match ($code) { 200, 201 => "ok" };';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0]->children()[1];
 *
 * assert($node instanceof MatchArmNode);
 * assert(count($node->conditions()) === 2 && !$node->isDefault());
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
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
