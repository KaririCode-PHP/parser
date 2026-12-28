<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a property read, plain or null-safe, with a
 * static or dynamic name; kind() is NodeKind::PropertyAccess or
 * NodeKind::NullsafePropertyAccess.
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
 * use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php $order?->customer;';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof PropertyAccessNode);
 * assert($node->property() === 'customer' && $node->isNullSafe());
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class PropertyAccessNode extends Node
{
    public function __construct(
        private readonly Node   $object,
        private readonly string $property,
        private readonly bool   $nullSafe,
        private readonly Span   $nodeSpan,
        private readonly ?Node  $nameExpression = null,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return $this->nullSafe ? NodeKind::NullsafePropertyAccess : NodeKind::PropertyAccess;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->object, ...($this->nameExpression !== null ? [$this->nameExpression] : [])];
    }
    public function object(): Node
    {
        return $this->object;
    }
    public function property(): string
    {
        return $this->property;
    }
    public function isNullSafe(): bool
    {
        return $this->nullSafe;
    }

    /** Dynamic member name (`$obj->$name`, `$obj->{expr}`), else null. */
    public function nameExpression(): ?Node
    {
        return $this->nameExpression;
    }
}
