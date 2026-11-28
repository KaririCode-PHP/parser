<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Decl;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class TraitUseNode extends Node
{
    /**
     * @param list<Node> $traits
     * @param list<Node> $adaptations
     */
    public function __construct(
        private readonly array $traits,
        private readonly array $adaptations,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::TraitUse;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->traits, ...$this->adaptations];
    }
    /** @return list<Node> */ public function traits(): array
    {
        return $this->traits;
    }
    /** @return list<Node> */ public function adaptations(): array
    {
        return $this->adaptations;
    }
}
