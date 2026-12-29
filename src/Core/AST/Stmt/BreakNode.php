<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `break`, with its optional level; kind() is
 * NodeKind::Break_.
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
 * use KaririCode\Parser\Core\AST\Expr\LiteralNode;
 * use KaririCode\Parser\Core\AST\Stmt\BreakNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php while (true) { break 2; }';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[1]->children()[0];
 *
 * assert($node instanceof BreakNode);
 * assert($node->expression() instanceof LiteralNode);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class BreakNode extends Node
{
    public function __construct(
        private readonly ?Node $expression,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Break_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->expression !== null ? [$this->expression] : [];
    }
    public function expression(): ?Node
    {
        return $this->expression;
    }
}
