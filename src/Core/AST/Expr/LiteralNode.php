<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a scalar literal: integer, float, string,
 * boolean, null or a magic constant; kind() is NodeKind::Literal.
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
 * use KaririCode\Parser\Core\AST\Expr\LiteralNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\TokenKind;
 *
 * $code = '<?php 19.90;';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof LiteralNode);
 * assert($node->literalKind() === TokenKind::LiteralFloat && $node->value() === '19.90');
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class LiteralNode extends Node
{
    public function __construct(
        private readonly TokenKind $literalKind,
        private readonly string    $value,
        private readonly Span      $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Literal;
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
    public function literalKind(): TokenKind
    {
        return $this->literalKind;
    }
    public function value(): string
    {
        return $this->value;
    }
}
