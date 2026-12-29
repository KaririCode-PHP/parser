<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a function declaration; kind() is
 * NodeKind::Function_.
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
 * use KaririCode\Parser\Core\AST\Decl\FunctionNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php function total(int ...$cents): int { return array_sum($cents); }';
 * $function = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($function instanceof FunctionNode && $function->name() === 'total');
 * assert($function->params()[0]->isVariadic());
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class FunctionNode extends Node
{
    /**
     * @param list<ParamNode> $params
     * @param list<AttributeGroupNode> $attributeGroups
     */
    public function __construct(
        private readonly string $name,
        private readonly array  $params,
        private readonly ?Node  $returnType,
        private readonly ?Node  $body,
        private readonly bool   $returnsRef,
        private readonly array  $attributeGroups,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Function_;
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
    public function returnsRef(): bool
    {
        return $this->returnsRef;
    }

    /** @return list<AttributeGroupNode> */
    public function attributeGroups(): array
    {
        return $this->attributeGroups;
    }
}
