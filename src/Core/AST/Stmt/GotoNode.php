<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `goto`; kind() is NodeKind::Goto_.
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
 * use KaririCode\Parser\Core\AST\Stmt\GotoNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php retry: goto retry;';
 * $node = (new PhpParser())->parse($code)->ast?->children()[1];
 *
 * assert($node instanceof GotoNode);
 * assert($node->expression() !== null);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class GotoNode extends Node
{
    public function __construct(
        private readonly ?Node $expression,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Goto_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->expression !== null ? [$this->expression] : [];
    }
    public function expression(): ?Node
    {
        return $this->expression;
    }
}
