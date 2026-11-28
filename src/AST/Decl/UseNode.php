<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Decl;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class UseNode extends Node
{
    public function __construct(
        private readonly string  $name,
        private readonly ?string $alias,
        private readonly string  $type,
        private readonly Span    $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Use_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [];
    }
    public function name(): string
    {
        return $this->name;
    }
    public function alias(): ?string
    {
        return $this->alias;
    }
    public function type(): string
    {
        return $this->type;
    }
}
