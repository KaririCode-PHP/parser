<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// ── For Statement ────────────────────────────────────────────────────
//
// Each clause is a comma-separated expression list, as in the Zend
// grammar (for_exprs): `for ($i = 0, $j = 9; $i < $j; $i++, $j--)`.

/**
 * The syntax-tree node for a `for` loop, with comma lists in each clause;
 * kind() is NodeKind::For_.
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
 * use KaririCode\Parser\Core\AST\Stmt\ForStmtNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php for ($i = 0, $n = count($rows); $i < $n; $i++) {}';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($node instanceof ForStmtNode);
 * assert(count($node->init()) === 2);
 * assert(count($node->condition()) === 1 && count($node->step()) === 1);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ForStmtNode extends Node
{
    /**
     * @param list<Node> $init
     * @param list<Node> $condition
     * @param list<Node> $step
     */
    public function __construct(
        private readonly array $init,
        private readonly array $condition,
        private readonly array $step,
        private readonly Node  $body,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::For_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->init, ...$this->condition, ...$this->step, $this->body];
    }
    /** @return list<Node> */
    public function init(): array
    {
        return $this->init;
    }
    /** @return list<Node> */
    public function condition(): array
    {
        return $this->condition;
    }
    /** @return list<Node> */
    public function step(): array
    {
        return $this->step;
    }
    public function body(): Node
    {
        return $this->body;
    }
}
