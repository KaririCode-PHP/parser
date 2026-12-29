<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `while` loop; kind() is NodeKind::While_.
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
 * use KaririCode\Parser\Core\AST\Expr\AssignNode;
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\AST\Stmt\WhileNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php while ($row = $statement->fetch()) {}';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($node instanceof WhileNode);
 * assert($node->condition() instanceof AssignNode && $node->body() instanceof BlockNode);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class WhileNode extends Node
{
    public function __construct(
        private readonly Node $condition,
        private readonly Node $body,
        private readonly Span $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::While_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->condition, $this->body];
    }
    public function condition(): Node
    {
        return $this->condition;
    }
    public function body(): Node
    {
        return $this->body;
    }
}
