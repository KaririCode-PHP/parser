<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a binary operation, with its operator token;
 * kind() is NodeKind::Binary.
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
 * use KaririCode\Parser\Core\AST\Expr\BinaryNode;
 * use KaririCode\Parser\Core\AST\Expr\VariableNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\TokenKind;
 *
 * $code = '<?php $price * $quantity;';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof BinaryNode);
 * assert($node->operator() === TokenKind::Asterisk);
 * assert($node->left() instanceof VariableNode && $node->right() instanceof VariableNode);
 * ```
 *
 * References: ADR-001 (binding powers). ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class BinaryNode extends Node
{
    public function __construct(
        private readonly TokenKind $operator,
        private readonly Node      $left,
        private readonly Node      $right,
        private readonly Span      $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Binary;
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
    public function operator(): TokenKind
    {
        return $this->operator;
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
