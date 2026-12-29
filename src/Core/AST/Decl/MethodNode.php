<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a method: visibility, modifiers, parameters,
 * return type and body; kind() is NodeKind::Method.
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
 * $code = '<?php class Order { public static function draft(): static { return new static(); } }';
 * $class = (new PhpParser())->parse($code)->ast?->children()[0];
 * assert($class instanceof ClassNode);
 *
 * $method = $class->members()[0];
 * assert($method instanceof MethodNode && $method->name() === 'draft');
 * assert($method->isStatic() && $method->visibility() === Visibility::Public);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class MethodNode extends Node
{
    /**
     * @param list<ParamNode> $params
     * @param list<AttributeGroupNode> $attributeGroups
     */
    public function __construct(
        private readonly string     $name,
        private readonly Visibility $visibility,
        private readonly bool       $isStatic,
        private readonly bool       $isAbstract,
        private readonly bool       $isFinal,
        private readonly bool       $returnsRef,
        private readonly array      $params,
        private readonly ?Node      $returnType,
        private readonly ?Node      $body,
        private readonly array      $attributeGroups,
        private readonly Span       $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Method;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->attributeGroups, ...$this->params, ...($this->returnType !== null ? [$this->returnType] : []), ...($this->body !== null ? [$this->body] : [])];
    }
    public function name(): string
    {
        return $this->name;
    }
    public function visibility(): Visibility
    {
        return $this->visibility;
    }
    public function isStatic(): bool
    {
        return $this->isStatic;
    }
    public function isAbstract(): bool
    {
        return $this->isAbstract;
    }
    public function isFinal(): bool
    {
        return $this->isFinal;
    }
    public function returnsRef(): bool
    {
        return $this->returnsRef;
    }
    /** @return list<ParamNode> */
    /** @return list<ParamNode> */
    public function params(): array
    {
        return $this->params;
    }
    public function returnType(): ?Node
    {
        return $this->returnType;
    }
    public function body(): ?Node
    {
        return $this->body;
    }

    /** @return list<AttributeGroupNode> */
    public function attributeGroups(): array
    {
        return $this->attributeGroups;
    }
}
