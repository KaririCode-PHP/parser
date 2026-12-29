<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an assignment, plain, by reference or compound;
 * kind() is NodeKind::Assign.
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
 * use KaririCode\Parser\Core\AST\Expr\AssignNode;
 * use KaririCode\Parser\Core\AST\Expr\VariableNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\TokenKind;
 *
 * $code = '<?php $total += $price;';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof AssignNode);
 * assert($node->operator() === TokenKind::PlusAssign);
 * assert($node->target() instanceof VariableNode && $node->target()->name() === '$total');
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class AssignNode extends Node
{
    public function __construct(
        private readonly TokenKind $operator,
        private readonly Node      $target,
        private readonly Node      $value,
        private readonly Span      $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Assign;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->target, $this->value];
    }
    public function operator(): TokenKind
    {
        return $this->operator;
    }
    public function target(): Node
    {
        return $this->target;
    }
    public function value(): Node
    {
        return $this->value;
    }
}
