<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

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
