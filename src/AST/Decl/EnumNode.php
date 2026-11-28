<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Decl;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class EnumNode extends Node
{
    /**
     * @param list<Node> $implements
     * @param list<Node> $members
     * @param list<AttributeGroupNode> $attributeGroups
     */
    public function __construct(
        private readonly string $name,
        private readonly ?Node  $scalarType,
        private readonly array  $implements,
        private readonly array  $members,
        private readonly array  $attributeGroups,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Enum_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->attributeGroups, ...($this->scalarType !== null ? [$this->scalarType] : []), ...$this->implements, ...$this->members];
    }
    public function name(): string
    {
        return $this->name;
    }
    public function scalarType(): ?Node
    {
        return $this->scalarType;
    }
    /** @return list<Node> */ public function implements_(): array
    {
        return $this->implements;
    }
    /** @return list<Node> */ public function members(): array
    {
        return $this->members;
    }

    /** @return list<AttributeGroupNode> */
    public function attributeGroups(): array
    {
        return $this->attributeGroups;
    }
}
