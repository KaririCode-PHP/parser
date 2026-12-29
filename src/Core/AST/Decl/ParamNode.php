<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\ValueObject\Span;

// ── Parameter Node ───────────────────────────────────────────────────
//
// ADR-003 §3.5 / SPEC-002 PromotedParamWithHooks: a parameter is
// promoted when it carries a visibility, `readonly`, or an asymmetric
// write modifier. $hooks is empty for non-hooked parameters. $name is
// stored without the leading "$".

/**
 * The syntax-tree node for a parameter, including constructor promotion
 * with asymmetric visibility and hooks; kind() is NodeKind::Param. name()
 * leaves out the `$`, unlike VariableNode::name().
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
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\ClassNode;
 * use KaririCode\Parser\Core\AST\Decl\MethodNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\Visibility;
 *
 * $code = '<?php class Order { public function __construct(public private(set) int $id = 0) {} }';
 * $class = (new PhpParser())->parse($code)->ast?->children()[0];
 * assert($class instanceof ClassNode && $class->members()[0] instanceof MethodNode);
 *
 * $param = $class->members()[0]->params()[0];
 * assert($param->name() === 'id' && $param->isPromoted());
 * assert($param->writeVisibility() === Visibility::Private);
 * ```
 *
 * References: ADR-003, SPEC-002. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ParamNode extends Node
{
    /**
     * @param list<PropertyHookNode>   $hooks
     * @param list<AttributeGroupNode> $attributeGroups
     */
    public function __construct(
        private readonly ?Node       $type,
        private readonly string      $name,
        private readonly ?Node       $default,
        private readonly bool        $variadic,
        private readonly bool        $byRef,
        private readonly ?Visibility $visibility,
        private readonly bool        $isReadonly,
        private readonly array       $hooks,
        private readonly Span        $nodeSpan,
        private readonly ?Visibility $writeVisibility = null,
        private readonly array       $attributeGroups = [],
        private readonly bool        $isFinal = false,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Param;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return [
            ...$this->attributeGroups,
            ...($this->type !== null ? [$this->type] : []),
            ...($this->default !== null ? [$this->default] : []),
            ...$this->hooks,
        ];
    }

    public function type(): ?Node
    {
        return $this->type;
    }
    public function name(): string
    {
        return $this->name;
    }
    public function default_(): ?Node
    {
        return $this->default;
    }
    public function isVariadic(): bool
    {
        return $this->variadic;
    }
    public function isByRef(): bool
    {
        return $this->byRef;
    }
    public function visibility(): ?Visibility
    {
        return $this->visibility;
    }
    public function writeVisibility(): ?Visibility
    {
        return $this->writeVisibility;
    }
    public function isReadonly(): bool
    {
        return $this->isReadonly;
    }
    /** @return list<PropertyHookNode> */
    public function hooks(): array
    {
        return $this->hooks;
    }
    /** @return list<AttributeGroupNode> */
    public function attributeGroups(): array
    {
        return $this->attributeGroups;
    }

    public function isFinal(): bool
    {
        return $this->isFinal;
    }

    /**
     * Whether the parameter declares a property of its constructor's class:
     * a visibility, readonly, final, or a hook list, even an empty one
     * (zend_compile_params()).
     */
    public function isPromoted(): bool
    {
        return $this->visibility !== null || $this->writeVisibility !== null || $this->isReadonly || $this->isFinal || $this->hooks !== []
            || $this->attribute('emptyHookList') === true;
    }
}
