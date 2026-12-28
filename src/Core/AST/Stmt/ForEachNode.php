<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `foreach` loop, with key, value, by-reference
 * or destructured; kind() is NodeKind::Foreach_.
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
 * use KaririCode\Parser\Core\AST\Expr\UnaryNode;
 * use KaririCode\Parser\Core\AST\Expr\VariableNode;
 * use KaririCode\Parser\Core\AST\Stmt\ForEachNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\TokenKind;
 *
 * $code = '<?php foreach ($items as $sku => &$quantity) {}';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($node instanceof ForEachNode);
 * assert($node->keyVariable() instanceof VariableNode);
 * $value = $node->valueVariable();
 * assert($value instanceof UnaryNode && $value->operator() === TokenKind::Ampersand);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ForEachNode extends Node
{
    public function __construct(
        private readonly Node  $iterable,
        private readonly ?Node $keyVariable,
        private readonly Node  $valueVariable,
        private readonly Node  $body,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Foreach_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        $children = [$this->iterable];
        if ($this->keyVariable !== null) {
            $children[] = $this->keyVariable;
        }
        $children[] = $this->valueVariable;
        $children[] = $this->body;

        return $children;
    }

    public function iterable(): Node
    {
        return $this->iterable;
    }
    public function keyVariable(): ?Node
    {
        return $this->keyVariable;
    }
    public function valueVariable(): Node
    {
        return $this->valueVariable;
    }
    public function body(): Node
    {
        return $this->body;
    }
}
