<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `declare` statement, with its directives and
 * optional body; kind() is NodeKind::Declare_.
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
 * use KaririCode\Parser\Core\AST\Stmt\DeclareNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php declare(strict_types=1);';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($node instanceof DeclareNode);
 * assert(array_keys($node->directives()) === ['strict_types']);
 * assert(!$node->hasBody());
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class DeclareNode extends Node
{
    /**
     * @param array<string, Node> $directives
     * @param list<Node> $statements
     */
    public function __construct(
        private readonly array $directives,
        private readonly array $statements,
        private readonly Span  $nodeSpan,
        private readonly bool $hasBody = false,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Declare_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...array_values($this->directives), ...$this->statements];
    }
    /** @return array<string, Node> */ public function directives(): array
    {
        return $this->directives;
    }
    public function hasBody(): bool
    {
        return $this->hasBody || $this->statements !== [];
    }

    /** @return list<Node> */ public function statements(): array
    {
        return $this->statements;
    }
}
