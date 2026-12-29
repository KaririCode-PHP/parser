<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// ── Use Group ────────────────────────────────────────────────────────
//
// `use A\{B, C as D};` and `use A, B;`. Each UseNode already carries the
// fully expanded name; $prefix is kept for faithful printing.

/**
 * The syntax-tree node for a `use` statement with several names or a group
 * prefix; kind() is NodeKind::UseGroup. prefix() keeps its trailing
 * backslash and is empty for a list without a group. The names of uses()
 * already include the prefix: do not join the two.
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
 * use KaririCode\Parser\Core\AST\Stmt\UseGroupNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php use App\Model\{Order, Invoice as Bill};';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($node instanceof UseGroupNode);
 * assert($node->prefix() === 'App\Model\\' && count($node->uses()) === 2);
 * assert($node->uses()[1]->name() === 'App\Model\Invoice');
 * assert($node->uses()[1]->alias() === 'Bill');
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class UseGroupNode extends Node
{
    /** @param list<UseNode> $uses */
    public function __construct(
        private readonly string $prefix,
        private readonly array  $uses,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::UseGroup;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->uses;
    }
    public function prefix(): string
    {
        return $this->prefix;
    }
    /** @return list<UseNode> */
    public function uses(): array
    {
        return $this->uses;
    }
}
