<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Decl;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class AttributeGroupNode extends Node
{
    /** @param list<AttributeNode> $attributes */
    public function __construct(
        private readonly array $attributes,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::AttributeGroup;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->attributes;
    }
    /** @return list<AttributeNode> */ public function attributes(): array
    {
        return $this->attributes;
    }
}
