<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an attribute group, one `#[...]` with its
 * attributes; kind() is NodeKind::AttributeGroup.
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
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\NodeKind;
 *
 * $ast = (new PhpParser())->parse('<?php #[Route("/orders"), Cached] class Orders {}')->ast;
 * $class = $ast?->children()[0];
 * assert($class instanceof ClassNode);
 *
 * $group = $class->attributeGroups()[0];
 * assert($group->kind() === NodeKind::AttributeGroup);
 * assert(count($group->attributes()) === 2);
 * ```
 *
 * References: PHP 8.0 attributes; ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class AttributeGroupNode extends Node
{
    /** @param list<AttributeNode> $attributes */
    public function __construct(
        private readonly array $attributes,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::AttributeGroup;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->attributes;
    }
    /** @return list<AttributeNode> */ public function attributes(): array
    {
        return $this->attributes;
    }
}
