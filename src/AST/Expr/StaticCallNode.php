<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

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
