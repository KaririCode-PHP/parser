<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `list()` destructuring target; kind() is
 * NodeKind::List_.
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
 * use KaririCode\Parser\Core\AST\Expr\ListNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php list($sku, $price) = $row;';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0]->children()[0];
 *
 * assert($node instanceof ListNode);
 * assert(count($node->variables()) === 2);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ListNode extends Node
{
    /** @param list<Node|null> $variables null = skipped position */
    public function __construct(
        private readonly array $variables,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::List_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return array_values(array_filter($this->variables, fn($n) => $n !== null));
    }
    /** @return list<Node|null> */ public function variables(): array
    {
        return $this->variables;
    }
}
