<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a namespace, braced or not, with its statements;
 * kind() is NodeKind::Namespace_.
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
 * use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php namespace App\Domain { final class Order {} }';
 * $namespace = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($namespace instanceof NamespaceNode);
 * assert($namespace->name() === 'App\Domain');
 * assert(count($namespace->statements()) === 1);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class NamespaceNode extends Node
{
    /** @param list<Node> $statements */
    public function __construct(
        private readonly ?string $name,
        private readonly array   $statements,
        private readonly Span    $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Namespace_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->statements;
    }
    public function name(): ?string
    {
        return $this->name;
    }
    /** @return list<Node> */
    public function statements(): array
    {
        return $this->statements;
    }
}
