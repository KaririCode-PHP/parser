<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an interface declaration, with its parents and
 * members; kind() is NodeKind::Interface_.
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
 * use KaririCode\Parser\Core\AST\Decl\InterfaceNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php interface Orders extends Countable { public function find(int $id): ?Order; }';
 * $interface = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($interface instanceof InterfaceNode && $interface->name() === 'Orders');
 * assert(count($interface->extends_()) === 1 && count($interface->members()) === 1);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class InterfaceNode extends Node
{
    /**
     * @param list<Node> $extends
     * @param list<Node> $members
     * @param list<AttributeGroupNode> $attributeGroups
     */
    public function __construct(
        private readonly string $name,
        private readonly array  $extends,
        private readonly array  $members,
        private readonly array  $attributeGroups,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Interface_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->attributeGroups, ...$this->extends, ...$this->members];
    }
    public function name(): string
    {
        return $this->name;
    }
    /** @return list<Node> */ public function extends_(): array
    {
        return $this->extends;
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
