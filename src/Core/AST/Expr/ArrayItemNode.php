<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for one element of an array literal or a
 * destructuring: key, value, by-reference or spread; kind() is
 * NodeKind::ArrayItem.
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
 * use KaririCode\Parser\Core\AST\Expr\ArrayItemNode;
 * use KaririCode\Parser\Core\AST\Expr\LiteralNode;
 * use KaririCode\Parser\Core\AST\Expr\VariableNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php ["id" => $id];';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0]->children()[0];
 *
 * assert($node instanceof ArrayItemNode);
 * assert($node->key() instanceof LiteralNode && $node->value() instanceof VariableNode);
 * assert(!$node->isUnpack());
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ArrayItemNode extends Node
{
    public function __construct(
        private readonly ?Node $key,
        private readonly Node  $value,
        private readonly bool  $unpack,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::ArrayItem;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->key !== null ? [$this->key, $this->value] : [$this->value];
    }
    public function key(): ?Node
    {
        return $this->key;
    }
    public function value(): Node
    {
        return $this->value;
    }
    public function isUnpack(): bool
    {
        return $this->unpack;
    }
}
