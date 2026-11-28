<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Decl;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class EnumCaseNode extends Node
{
    /**
     * @param list<AttributeGroupNode> $attributeGroups
     */
    public function __construct(
        private readonly string $name,
        private readonly ?Node  $value,
        private readonly array  $attributeGroups,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::EnumCase;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->attributeGroups, ...($this->value !== null ? [$this->value] : [])];
    }
    public function name(): string
    {
        return $this->name;
    }
    public function value(): ?Node
    {
        return $this->value;
    }

    /** @return list<AttributeGroupNode> */
    public function attributeGroups(): array
    {
        return $this->attributeGroups;
    }
}
