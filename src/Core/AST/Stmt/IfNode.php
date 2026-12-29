<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an `if` with its `elseif` clauses and `else`,
 * braced or in alternative syntax; kind() is NodeKind::If_.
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
 * use KaririCode\Parser\Core\AST\Stmt\IfNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php if ($paid): elseif ($open): else: endif;';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($node instanceof IfNode);
 * assert(count($node->elseIfClauses()) === 1 && $node->elseBranch() !== null);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class IfNode extends Node
{
    /** @param list<Node> $elseIfClauses */
    public function __construct(
        private readonly Node  $condition,
        private readonly Node  $thenBranch,
        private readonly array $elseIfClauses,
        private readonly ?Node $elseBranch,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::If_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        $children = [$this->condition, $this->thenBranch, ...$this->elseIfClauses];
        if ($this->elseBranch !== null) {
            $children[] = $this->elseBranch;
        }

        return $children;
    }

    public function condition(): Node
    {
        return $this->condition;
    }
    public function thenBranch(): Node
    {
        return $this->thenBranch;
    }
    /** @return list<Node> */
    public function elseIfClauses(): array
    {
        return $this->elseIfClauses;
    }
    public function elseBranch(): ?Node
    {
        return $this->elseBranch;
    }
}
