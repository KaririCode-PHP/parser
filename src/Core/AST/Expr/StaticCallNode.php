<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a static method call; kind() is
 * NodeKind::StaticCall.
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
 * use KaririCode\Parser\Core\AST\Expr\StaticCallNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php Order::create($data);';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof StaticCallNode);
 * assert($node->class_() instanceof NameNode && $node->method() === 'create');
 * assert(count($node->arguments()) === 1);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class StaticCallNode extends Node
{
    /** @param list<Node> $arguments */
    public function __construct(
        private readonly Node   $class_,
        private readonly string $method,
        private readonly array  $arguments,
        private readonly Span   $nodeSpan,
        private readonly ?Node  $nameExpression = null,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::StaticCall;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->class_, ...($this->nameExpression !== null ? [$this->nameExpression] : []), ...$this->arguments];
    }
    public function class_(): Node
    {
        return $this->class_;
    }
    public function method(): string
    {
        return $this->method;
    }
    /** @return list<Node> */ public function arguments(): array
    {
        return $this->arguments;
    }

    /** Dynamic member name (`$obj->$name`, `$obj->{expr}`), else null. */
    public function nameExpression(): ?Node
    {
        return $this->nameExpression;
    }
}
