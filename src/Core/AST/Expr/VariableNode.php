<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a variable, including variable variables; kind()
 * is NodeKind::Variable. name() includes the `$`.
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
 * use KaririCode\Parser\Core\AST\Expr\VariableNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php $order;';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof VariableNode);
 * assert($node->name() === '$order' && $node->nameExpression() === null);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class VariableNode extends Node
{
    public function __construct(
        private readonly string $name,
        private readonly Span   $nodeSpan,
        private readonly ?Node  $nameExpression = null,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Variable;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->nameExpression === null ? [] : [$this->nameExpression];
    }
    public function nameExpression(): ?Node
    {
        return $this->nameExpression;
    }
    public function name(): string
    {
        return $this->name;
    }
}
