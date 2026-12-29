<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an enum declaration, pure or backed; kind() is
 * NodeKind::Enum_.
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
 * use KaririCode\Parser\Core\AST\Decl\EnumNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php enum Status: string { case Paid = "paid"; case Open = "open"; }';
 * $enum = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($enum instanceof EnumNode && $enum->name() === 'Status');
 * assert($enum->scalarType() !== null);
 * assert(count($enum->members()) === 2);
 * ```
 *
 * References: PHP 8.1 enumerations; ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class EnumNode extends Node
{
    /**
     * @param list<Node> $implements
     * @param list<Node> $members
     * @param list<AttributeGroupNode> $attributeGroups
     */
    public function __construct(
        private readonly string $name,
        private readonly ?Node  $scalarType,
        private readonly array  $implements,
        private readonly array  $members,
        private readonly array  $attributeGroups,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Enum_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->attributeGroups, ...($this->scalarType !== null ? [$this->scalarType] : []), ...$this->implements, ...$this->members];
    }
    public function name(): string
    {
        return $this->name;
    }
    public function scalarType(): ?Node
    {
        return $this->scalarType;
    }
    /** @return list<Node> */ public function implements_(): array
    {
        return $this->implements;
    }
    /** @return list<Node> */ public function members(): array
    {
        return $this->members;
    }

    /** @return list<AttributeGroupNode> */
    public function attributeGroups(): array
    {
        return $this->attributeGroups;
    }
}
