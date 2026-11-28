<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Decl;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class NamespaceNode extends Node
{
    /** @param list<Node> $statements */
    public function __construct(
        private readonly ?string $name,
        private readonly array   $statements,
        private readonly Span    $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Namespace_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->statements;
    }
    public function name(): ?string
    {
        return $this->name;
    }
    /** @return list<Node> */
    public function statements(): array
    {
        return $this->statements;
    }
}
