<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Decl\AttributeGroupNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// Namespace-level constants: `const A = 1, B = 2;`

/**
 * The syntax-tree node for a namespace-level `const` statement; kind() is
 * NodeKind::Const_.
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
 *     const VERSION = '4.1.0';
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ConstNode extends Node
{
    /**
     * @param array<string, Node>        $constants
     * @param list<AttributeGroupNode>   $attributeGroups PHP 8.5: `#[A] const X = 1;`
     */
    public function __construct(
        private readonly array $constants,
        private readonly Span  $nodeSpan,
        private readonly array $attributeGroups = [],
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Const_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->attributeGroups, ...array_values($this->constants)];
    }

    /** @return list<AttributeGroupNode> */
    public function attributeGroups(): array
    {
        return $this->attributeGroups;
    }
    /** @return array<string, Node> */
    public function constants(): array
    {
        return $this->constants;
    }
}
