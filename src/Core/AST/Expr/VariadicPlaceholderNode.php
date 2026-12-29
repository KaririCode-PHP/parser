<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// ── Variadic Placeholder ─────────────────────────────────────────────
//
// Represents the `...` in first-class callable syntax: foo(...).
// PHP 8.1. Distinct from SpreadNode (which wraps an operand).
// Ref: wiki.php.net/rfc/first_class_callable_syntax

/**
 * The syntax-tree node for the `...` of a first-class callable; kind() is
 * NodeKind::VariadicPlaceholder.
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
 * use KaririCode\Parser\Core\AST\Expr\VariadicPlaceholderNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\NodeKind;
 *
 * $code = '<?php strlen(...);';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0]->children()[1];
 *
 * assert($node instanceof VariadicPlaceholderNode);
 * assert($node->kind() === NodeKind::VariadicPlaceholder);
 * ```
 *
 * References: PHP 8.1 first-class callable syntax; ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class VariadicPlaceholderNode extends Node
{
    public function __construct(
        private readonly Span $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::VariadicPlaceholder;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [];
    }
}
