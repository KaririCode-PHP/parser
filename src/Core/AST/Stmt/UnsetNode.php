<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an `unset` statement; kind() is
 * NodeKind::Unset_.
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
 * use KaririCode\Parser\Core\AST\Stmt\UnsetNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php unset($cache[$key], $draft);';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($node instanceof UnsetNode);
 * assert(count($node->variables()) === 2);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class UnsetNode extends Node
{
    /** @param list<Node> $variables */
    public function __construct(
        private readonly array $variables,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Unset_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->variables;
    }
    /** @return list<Node> */ public function variables(): array
    {
        return $this->variables;
    }
}
