<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an `include`, `include_once`, `require` or
 * `require_once`; kind() is NodeKind::Include_.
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
 * use KaririCode\Parser\Core\AST\Expr\IncludeNode;
 * use KaririCode\Parser\Core\AST\Expr\LiteralNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\TokenKind;
 *
 * $code = '<?php require_once "bootstrap.php";';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof IncludeNode);
 * assert($node->includeKind() === TokenKind::KwRequireOnce);
 * assert($node->expression() instanceof LiteralNode);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class IncludeNode extends Node
{
    public function __construct(
        private readonly TokenKind $includeKind,
        private readonly Node      $expression,
        private readonly Span      $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Include_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->expression];
    }
    public function includeKind(): TokenKind
    {
        return $this->includeKind;
    }
    public function expression(): Node
    {
        return $this->expression;
    }
}
