<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an offset read or write; kind() is
 * NodeKind::ArrayAccess.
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
 * use KaririCode\Parser\Core\AST\Expr\ArrayAccessNode;
 * use KaririCode\Parser\Core\AST\Expr\LiteralNode;
 * use KaririCode\Parser\Core\AST\Expr\VariableNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php $order["total"];';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof ArrayAccessNode);
 * assert($node->array() instanceof VariableNode && $node->array()->name() === '$order');
 * assert($node->index() instanceof LiteralNode);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ArrayAccessNode extends Node
{
    public function __construct(
        private readonly Node  $array,
        private readonly ?Node $index,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::ArrayAccess;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->index !== null ? [$this->array, $this->index] : [$this->array];
    }
    public function array(): Node
    {
        return $this->array;
    }
    public function index(): ?Node
    {
        return $this->index;
    }
}
