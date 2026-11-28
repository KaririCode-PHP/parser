<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class PropertyAccessNode extends Node
{
    public function __construct(
        private readonly Node   $object,
        private readonly string $property,
        private readonly bool   $nullSafe,
        private readonly Span   $nodeSpan,
        private readonly ?Node  $nameExpression = null,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return $this->nullSafe ? NodeKind::NullsafePropertyAccess : NodeKind::PropertyAccess;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->object, ...($this->nameExpression !== null ? [$this->nameExpression] : [])];
    }
    public function object(): Node
    {
        return $this->object;
    }
    public function property(): string
    {
        return $this->property;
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
