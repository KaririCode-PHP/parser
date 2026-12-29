<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// `exit`, `exit()`, `exit(1)`, `die('msg')` — the operand is optional.

/**
 * The syntax-tree node for an `exit` or `die`, with its optional operand;
 * kind() is NodeKind::Exit_.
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
 * use KaririCode\Parser\Core\AST\Expr\ExitNode;
 * use KaririCode\Parser\Core\AST\Expr\LiteralNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php exit(1);';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof ExitNode);
 * assert($node->operand() instanceof LiteralNode && $node->operand()->value() === '1');
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ExitNode extends Node
{
    public function __construct(
        private readonly ?Node $operand,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Exit_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->operand !== null ? [$this->operand] : [];
    }
    public function operand(): ?Node
    {
        return $this->operand;
    }
}
