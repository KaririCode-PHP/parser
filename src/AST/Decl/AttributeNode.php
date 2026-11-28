<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Decl;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class AttributeNode extends Node
{
    /** @param list<Node> $arguments */
    public function __construct(
        private readonly string $name,
        private readonly array  $arguments,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Attribute;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->arguments;
    }
    public function name(): string
    {
        return $this->name;
    }
    /** @return list<Node> */ public function arguments(): array
    {
        return $this->arguments;
    }
}
