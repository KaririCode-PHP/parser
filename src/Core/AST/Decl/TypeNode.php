<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a type: a name, nullable, union, intersection or
 * DNF; kind() is NodeKind::UnionType, IntersectionType, NullableType or
 * TypeNode.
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
 * use KaririCode\Parser\Core\AST\Decl\TypeNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\NodeKind;
 *
 * $code = '<?php function each((Countable&Traversable)|null $items) {}';
 * $function = (new PhpParser())->parse($code)->ast?->children()[0];
 * assert($function instanceof FunctionNode);
 *
 * $type = $function->params()[0]->type();
 * assert($type instanceof TypeNode && $type->isUnion());
 * assert($type->kind() === NodeKind::UnionType && count($type->parts()) === 2);
 * ```
 *
 * References: PHP 8.2 DNF types; ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class TypeNode extends Node
{
    /** @param list<Node> $parts For union/intersection; single for simple type */
    public function __construct(
        private readonly string $name,
        private readonly bool   $isNullable,
        private readonly bool   $isUnion,
        private readonly bool   $isIntersection,
        private readonly array  $parts,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        if ($this->isUnion) {
            return NodeKind::UnionType;
        }
        if ($this->isIntersection) {
            return NodeKind::IntersectionType;
        }
        if ($this->isNullable) {
            return NodeKind::NullableType;
        }
        return NodeKind::TypeNode;
    }

    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->parts;
    }
    public function name(): string
    {
        return $this->name;
    }
    public function isNullable(): bool
    {
        return $this->isNullable;
    }
    public function isUnion(): bool
    {
        return $this->isUnion;
    }
    public function isIntersection(): bool
    {
        return $this->isIntersection;
    }
    /** @return list<Node> */ public function parts(): array
    {
        return $this->parts;
    }
}
