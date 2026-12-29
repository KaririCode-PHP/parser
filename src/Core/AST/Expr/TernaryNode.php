<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a ternary, full or short (`?:`); kind() is
 * NodeKind::Ternary.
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
 * use KaririCode\Parser\Core\AST\Expr\TernaryNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php $isAdmin ?: "guest";';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof TernaryNode);
 * assert($node->thenBranch() === null && $node->elseBranch() instanceof LiteralNode);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class TernaryNode extends Node
{
    public function __construct(
        private readonly Node  $condition,
        private readonly ?Node $thenBranch,
        private readonly Node  $elseBranch,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Ternary;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return $this->thenBranch !== null
            ? [$this->condition, $this->thenBranch, $this->elseBranch]
            : [$this->condition, $this->elseBranch];
    }

    public function condition(): Node
    {
        return $this->condition;
    }
    public function thenBranch(): ?Node
    {
        return $this->thenBranch;
    }
    public function elseBranch(): Node
    {
        return $this->elseBranch;
    }
}
