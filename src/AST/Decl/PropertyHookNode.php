<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Decl;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\ValueObject\Span;

// ── Property Hook Node ───────────────────────────────────────────────
//
// ADR-003 §3.1. Each hook carries its kind (Get, GetByRef, Set),
// optional parameter (for set(TypeExpr $value)), and body
// (ExprNode for short form, BlockNode for block, null for abstract).

final class PropertyHookNode extends Node
{
    public function __construct(
        private readonly PropertyHookKind $hookKind,
        private readonly bool             $isFinal,
        private readonly bool             $isAbstract,
        private readonly bool             $isShort,
        private readonly ?ParamNode       $param,
        private readonly ?Node            $body,
        private readonly Span             $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::PropertyHook;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...($this->param !== null ? [$this->param] : []), ...($this->body !== null ? [$this->body] : [])];
    }
    public function hookKind(): PropertyHookKind
    {
        return $this->hookKind;
    }
    public function isFinal(): bool
    {
        return $this->isFinal;
    }
    public function isAbstract(): bool
    {
        return $this->isAbstract;
    }
    public function isShort(): bool
    {
        return $this->isShort;
    }
    public function param(): ?ParamNode
    {
        return $this->param;
    }
    public function body(): ?Node
    {
        return $this->body;
    }
}
