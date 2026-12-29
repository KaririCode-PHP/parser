<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an `eval()` call; the parser never evaluates it;
 * kind() is NodeKind::Eval_.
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
 * use KaririCode\Parser\Core\AST\Expr\EvalNode;
 * use KaririCode\Parser\Core\AST\Expr\VariableNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php eval($snippet);';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof EvalNode);
 * assert($node->operand() instanceof VariableNode && $node->operand()->name() === '$snippet');
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class EvalNode extends Node
{
    public function __construct(
        private readonly Node $operand,
        private readonly Span $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Eval_;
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
