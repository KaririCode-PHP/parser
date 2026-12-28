<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for one case of an enum, with its backing value;
 * kind() is NodeKind::EnumCase.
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
 * use KaririCode\Parser\Core\AST\Decl\EnumCaseNode;
 * use KaririCode\Parser\Core\AST\Decl\EnumNode;
 * use KaririCode\Parser\Core\AST\Expr\LiteralNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $ast = (new PhpParser())->parse('<?php enum Status: string { case Paid = "paid"; }')->ast;
 * $enum = $ast?->children()[0];
 * assert($enum instanceof EnumNode);
 *
 * $case = $enum->members()[0];
 * assert($case instanceof EnumCaseNode && $case->name() === 'Paid');
 * assert($case->value() instanceof LiteralNode);
 * ```
 *
 * References: PHP 8.1 enumerations; ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class EnumCaseNode extends Node
{
    /**
     * @param list<AttributeGroupNode> $attributeGroups
     */
    public function __construct(
        private readonly string $name,
        private readonly ?Node  $value,
        private readonly array  $attributeGroups,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::EnumCase;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->attributeGroups, ...($this->value !== null ? [$this->value] : [])];
    }
    public function name(): string
    {
        return $this->name;
    }
    public function value(): ?Node
    {
        return $this->value;
    }

    /** @return list<AttributeGroupNode> */
    public function attributeGroups(): array
    {
        return $this->attributeGroups;
    }
}
