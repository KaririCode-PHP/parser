<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\ValueObject\Span;

// ── Property Hook Node ───────────────────────────────────────────────
//
// ADR-003 §3.1. Each hook carries its kind (Get, GetByRef, Set),
// optional parameter (for set(TypeExpr $value)), and body
// (ExprNode for short form, BlockNode for block, null for abstract).

/**
 * The syntax-tree node for one property hook, `get` or `set`, short or with
 * a body; kind() is NodeKind::PropertyHook.
 *
 * Preconditions: built by the parser from a span of source; its children
 * are nodes of the same tree.
 *
 * Thread-safety: immutable; withAttribute() returns an annotated copy.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     get => strtoupper($this->name);
 *
 * References: ADR-003, SPEC-002. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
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
        return [...$this->syntaxAttributeGroups(), ...($this->param !== null ? [$this->param] : []), ...($this->body !== null ? [$this->body] : [])];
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
