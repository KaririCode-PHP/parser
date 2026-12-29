<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// One item of `static $a = 1, $b;` — mirrors the grammar's static_var.

/**
 * The syntax-tree node for one variable of a `static` statement, with its
 * default; kind() is NodeKind::StaticVariable.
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
 * use KaririCode\Parser\Core\AST\Stmt\StaticVariableNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php static $count = 0;';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof StaticVariableNode);
 * assert($node->variable()->name() === '$count');
 * assert($node->default_() instanceof LiteralNode);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class StaticVariableNode extends Node
{
    public function __construct(
        private readonly VariableNode $variable,
        private readonly ?Node        $default,
        private readonly Span         $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::StaticVariable;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->variable, ...($this->default !== null ? [$this->default] : [])];
    }
    public function variable(): VariableNode
    {
        return $this->variable;
    }
    public function default_(): ?Node
    {
        return $this->default;
    }
}
