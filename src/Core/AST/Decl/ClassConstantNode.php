<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\ValueObject\Span;

// ── Class Constant Node ──────────────────────────────────────────────
//
// One node per constant: `const A = 1, B = 2;` yields two nodes that
// share modifiers. $type is set for PHP 8.3 typed class constants.

/**
 * The syntax-tree node for a class constant, with its visibility, the PHP
 * 8.3 type and `final`; kind() is NodeKind::ClassConstant.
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
 * use KaririCode\Parser\Core\AST\Decl\ClassConstantNode;
 * use KaririCode\Parser\Core\AST\Decl\ClassNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\Visibility;
 *
 * $ast = (new PhpParser())->parse('<?php class Cart { final public const int MAX_ITEMS = 50; }')->ast;
 * $class = $ast?->children()[0];
 * assert($class instanceof ClassNode);
 *
 * $constant = $class->members()[0];
 * assert($constant instanceof ClassConstantNode);
 * assert($constant->name() === 'MAX_ITEMS' && $constant->isFinal());
 * assert($constant->visibility() === Visibility::Public);
 * ```
 *
 * References: PHP 8.3 typed class constants; ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ClassConstantNode extends Node
{
    /** @param list<AttributeGroupNode> $attributeGroups */
    public function __construct(
        private readonly Visibility $visibility,
        private readonly string     $name,
        private readonly Node       $value,
        private readonly ?Node      $type,
        private readonly bool       $isFinal,
        private readonly Span       $nodeSpan,
        private readonly array      $attributeGroups = [],
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::ClassConstant;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return [...$this->attributeGroups, ...($this->type !== null ? [$this->type] : []), $this->value];
    }

    public function visibility(): Visibility
    {
        return $this->visibility;
    }
    public function name(): string
    {
        return $this->name;
    }
    public function value(): Node
    {
        return $this->value;
    }
    public function type(): ?Node
    {
        return $this->type;
    }
    public function isFinal(): bool
    {
        return $this->isFinal;
    }
    /** @return list<AttributeGroupNode> */
    public function attributeGroups(): array
    {
        return $this->attributeGroups;
    }
}
