<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `try` block with its catch clauses and
 * `finally`; kind() is NodeKind::Try_.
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
 * use KaririCode\Parser\Core\AST\Stmt\TryCatchNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php try { pay(); } catch (Declined $e) {} finally { release(); }';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($node instanceof TryCatchNode);
 * assert(count($node->catchClauses()) === 1 && $node->finallyBlock() !== null);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class TryCatchNode extends Node
{
    /** @param list<Node> $catchClauses */
    public function __construct(
        private readonly Node  $tryBlock,
        private readonly array $catchClauses,
        private readonly ?Node $finallyBlock,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Try_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        $children = [$this->tryBlock, ...$this->catchClauses];
        if ($this->finallyBlock !== null) {
            $children[] = $this->finallyBlock;
        }

        return $children;
    }

    public function tryBlock(): Node
    {
        return $this->tryBlock;
    }
    /** @return list<Node> */
    public function catchClauses(): array
    {
        return $this->catchClauses;
    }
    public function finallyBlock(): ?Node
    {
        return $this->finallyBlock;
    }
}
