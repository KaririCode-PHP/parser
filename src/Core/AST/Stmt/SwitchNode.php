<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `switch` statement; kind() is
 * NodeKind::Switch_.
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
 * use KaririCode\Parser\Core\AST\Stmt\SwitchNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php switch ($method) { case "GET": break; default: break; }';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($node instanceof SwitchNode);
 * assert($node->discriminant() instanceof VariableNode && count($node->cases()) === 2);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class SwitchNode extends Node
{
    /** @param list<SwitchCaseNode> $cases */
    public function __construct(
        private readonly Node  $discriminant,
        private readonly array $cases,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Switch_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->discriminant, ...$this->cases];
    }
    public function discriminant(): Node
    {
        return $this->discriminant;
    }
    /** @return list<SwitchCaseNode> */ public function cases(): array
    {
        return $this->cases;
    }
}
