<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Decl\ParamNode;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class ClosureNode extends Node
{
    /**
     * @param list<ParamNode> $params
     * @param list<Node> $uses
     */
    public function __construct(
        private readonly bool  $isStatic,
        private readonly bool  $returnsRef,
        private readonly array $params,
        private readonly array $uses,
        private readonly ?Node $returnType,
        private readonly ?Node $body,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Closure;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->params, ...$this->uses, ...($this->body !== null ? [$this->body] : [])];
    }
    public function isStatic(): bool
    {
        return $this->isStatic;
    }
    public function returnsRef(): bool
    {
        return $this->returnsRef;
    }
    /** @return list<ParamNode> */ public function params(): array
    {
        return $this->params;
    }
    /** @return list<Node> */ public function uses(): array
    {
        return $this->uses;
    }
    public function returnType(): ?Node
    {
        return $this->returnType;
    }
    public function body(): ?Node
    {
        return $this->body;
    }
}
