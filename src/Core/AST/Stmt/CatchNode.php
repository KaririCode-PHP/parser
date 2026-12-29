<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `catch` clause, with its types and variable;
 * kind() is NodeKind::Catch_. variable() includes the `$`; it is null when
 * the clause names no variable.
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
 * use KaririCode\Parser\Core\AST\Stmt\CatchNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php try {} catch (NotFound | Gone $e) {}';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[1];
 *
 * assert($node instanceof CatchNode);
 * assert(count($node->types()) === 2);
 * assert($node->variable() === '$e');
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class CatchNode extends Node
{
    /** @param list<Node> $types */
    public function __construct(
        private readonly array   $types,
        private readonly ?string $variable,
        private readonly Node    $body,
        private readonly Span    $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Catch_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->types, $this->body];
    }
    /** @return list<Node> */ public function types(): array
    {
        return $this->types;
    }
    public function variable(): ?string
    {
        return $this->variable;
    }
    public function body(): Node
    {
        return $this->body;
    }
}
