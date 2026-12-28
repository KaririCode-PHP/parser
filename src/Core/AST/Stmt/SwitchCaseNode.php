<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `case` or `default` of a switch, with its
 * statements; kind() is NodeKind::SwitchCase.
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
 * use KaririCode\Parser\Core\AST\Stmt\SwitchCaseNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php switch ($method) { case "GET": break; default: break; }';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[1];
 *
 * assert($node instanceof SwitchCaseNode);
 * assert(!$node->isDefault() && $node->test() instanceof LiteralNode);
 * assert(count($node->body()) === 1);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class SwitchCaseNode extends Node
{
    /** @param list<Node> $body */
    public function __construct(
        private readonly ?Node $test,
        private readonly array $body,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::SwitchCase;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->test !== null ? [$this->test, ...$this->body] : [...$this->body];
    }
    public function isDefault(): bool
    {
        return $this->test === null;
    }
    public function test(): ?Node
    {
        return $this->test;
    }
    /** @return list<Node> */ public function body(): array
    {
        return $this->body;
    }
}
