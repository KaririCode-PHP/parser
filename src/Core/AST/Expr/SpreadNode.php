<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an argument unpacked with `...`; kind() is
 * NodeKind::Spread.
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
 * use KaririCode\Parser\Core\AST\Expr\SpreadNode;
 * use KaririCode\Parser\Core\AST\Expr\VariableNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php array_merge(...$pages);';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0]->children()[1];
 *
 * assert($node instanceof SpreadNode);
 * assert($node->operand() instanceof VariableNode && $node->operand()->name() === '$pages');
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class SpreadNode extends Node
{
    public function __construct(
        private readonly Node $operand,
        private readonly Span $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Spread;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->operand];
    }
    public function operand(): Node
    {
        return $this->operand;
    }
}
