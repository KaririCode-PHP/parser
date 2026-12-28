<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `do ... while` loop; kind() is
 * NodeKind::DoWhile.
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
 * use KaririCode\Parser\Core\AST\Expr\BinaryNode;
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\AST\Stmt\DoWhileNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php do { $line = next($lines); } while ($line !== false);';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($node instanceof DoWhileNode);
 * assert($node->body() instanceof BlockNode && $node->condition() instanceof BinaryNode);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class DoWhileNode extends Node
{
    public function __construct(
        private readonly Node $body,
        private readonly Node $condition,
        private readonly Span $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::DoWhile;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->body, $this->condition];
    }
    public function body(): Node
    {
        return $this->body;
    }
    public function condition(): Node
    {
        return $this->condition;
    }
}
