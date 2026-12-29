<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a function call, including calls of callable
 * expressions; kind() is NodeKind::FunctionCall.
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
 * use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
 * use KaririCode\Parser\Core\AST\Expr\NameNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php array_map($format, $orders);';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof FunctionCallNode);
 * assert($node->callee() instanceof NameNode && $node->callee()->name() === 'array_map');
 * assert(count($node->arguments()) === 2);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class FunctionCallNode extends Node
{
    /** @param list<Node> $arguments */
    public function __construct(
        private readonly Node  $callee,
        private readonly array $arguments,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::FunctionCall;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->callee, ...$this->arguments];
    }
    public function callee(): Node
    {
        return $this->callee;
    }
    /** @return list<Node> */
    public function arguments(): array
    {
        return $this->arguments;
    }
}
