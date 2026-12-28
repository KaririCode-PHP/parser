<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an instantiation, of a named or an anonymous
 * class; kind() is NodeKind::New_.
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
 * use KaririCode\Parser\Core\AST\Expr\NameNode;
 * use KaririCode\Parser\Core\AST\Expr\NewNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php new Order(7);';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof NewNode);
 * assert($node->class_() instanceof NameNode && $node->class_()->name() === 'Order');
 * assert(count($node->arguments()) === 1);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class NewNode extends Node
{
    /** @param list<Node> $arguments */
    public function __construct(
        private readonly Node  $class_,
        private readonly array $arguments,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::New_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->class_, ...$this->arguments];
    }
    public function class_(): Node
    {
        return $this->class_;
    }
    /** @return list<Node> */
    public function arguments(): array
    {
        return $this->arguments;
    }
}
