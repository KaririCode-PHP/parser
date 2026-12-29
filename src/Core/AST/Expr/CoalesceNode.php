<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a null-coalescing operation; kind() is
 * NodeKind::Coalesce.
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
 * use KaririCode\Parser\Core\AST\Expr\CoalesceNode;
 * use KaririCode\Parser\Core\AST\Expr\LiteralNode;
 * use KaririCode\Parser\Core\AST\Expr\VariableNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php $name ?? "guest";';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof CoalesceNode);
 * assert($node->left() instanceof VariableNode && $node->right() instanceof LiteralNode);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class CoalesceNode extends Node
{
    public function __construct(
        private readonly Node $left,
        private readonly Node $right,
        private readonly Span $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Coalesce;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->left, $this->right];
    }
    public function left(): Node
    {
        return $this->left;
    }
    public function right(): Node
    {
        return $this->right;
    }
}
