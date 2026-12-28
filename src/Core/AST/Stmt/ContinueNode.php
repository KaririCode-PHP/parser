<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `continue`, with its optional level; kind() is
 * NodeKind::Continue_.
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
 * use KaririCode\Parser\Core\AST\Stmt\ContinueNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php foreach ($orders as $order) { continue; }';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[2]->children()[0];
 *
 * assert($node instanceof ContinueNode);
 * assert($node->expression() === null);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ContinueNode extends Node
{
    public function __construct(
        private readonly ?Node $expression,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Continue_;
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
