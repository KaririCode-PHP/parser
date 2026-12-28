<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a method call, plain or null-safe, with a static
 * or dynamic name; kind() is NodeKind::MethodCall or
 * NodeKind::NullsafeMethodCall.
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
 * use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\NodeKind;
 *
 * $code = '<?php $order?->total();';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof MethodCallNode);
 * assert($node->method() === 'total' && $node->isNullSafe());
 * assert($node->kind() === NodeKind::NullsafeMethodCall);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class MethodCallNode extends Node
{
    /** @param list<Node> $arguments */
    public function __construct(
        private readonly Node   $object,
        private readonly string $method,
        private readonly array  $arguments,
        private readonly bool   $nullSafe,
        private readonly Span   $nodeSpan,
        private readonly ?Node  $nameExpression = null,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return $this->nullSafe ? NodeKind::NullsafeMethodCall : NodeKind::MethodCall;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->object, ...($this->nameExpression !== null ? [$this->nameExpression] : []), ...$this->arguments];
    }
    public function object(): Node
    {
        return $this->object;
    }
    public function method(): string
    {
        return $this->method;
    }
    /** @return list<Node> */ public function arguments(): array
    {
        return $this->arguments;
    }
    public function isNullSafe(): bool
    {
        return $this->nullSafe;
    }

    /** Dynamic member name (`$obj->$name`, `$obj->{expr}`), else null. */
    public function nameExpression(): ?Node
    {
        return $this->nameExpression;
    }
}
