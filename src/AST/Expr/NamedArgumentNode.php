<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class NamedArgumentNode extends Node
{
    public function __construct(
        private readonly string $name,
        private readonly Node   $value,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::NamedArgument;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->value];
    }
    public function name(): string
    {
        return $this->name;
    }
    public function value(): Node
    {
        return $this->value;
    }
}
