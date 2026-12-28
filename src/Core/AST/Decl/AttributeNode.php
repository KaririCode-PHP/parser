<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for one attribute inside a group: a class name and
 * its arguments; kind() is NodeKind::Attribute.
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
 *
 * $ast = (new PhpParser())->parse('<?php #[Route("/orders", methods: ["GET"])] class Orders {}')->ast;
 * $class = $ast?->children()[0];
 * assert($class instanceof ClassNode);
 *
 * $attribute = $class->attributeGroups()[0]->attributes()[0];
 * assert($attribute->name() === 'Route');
 * assert(count($attribute->arguments()) === 2);
 * ```
 *
 * References: PHP 8.0 attributes; ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class AttributeNode extends Node
{
    /** @param list<Node> $arguments */
    public function __construct(
        private readonly string $name,
        private readonly array  $arguments,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Attribute;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->arguments;
    }
    public function name(): string
    {
        return $this->name;
    }
    /** @return list<Node> */ public function arguments(): array
    {
        return $this->arguments;
    }
}
