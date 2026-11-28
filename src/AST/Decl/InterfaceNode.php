<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Decl;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class InterfaceNode extends Node
{
    /**
     * @param list<Node> $extends
     * @param list<Node> $members
     * @param list<AttributeGroupNode> $attributeGroups
     */
    public function __construct(
        private readonly string $name,
        private readonly array  $extends,
        private readonly array  $members,
        private readonly array  $attributeGroups,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Interface_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->attributeGroups, ...$this->extends, ...$this->members];
    }
    public function name(): string
    {
        return $this->name;
    }
    /** @return list<Node> */ public function extends_(): array
    {
        return $this->extends;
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
