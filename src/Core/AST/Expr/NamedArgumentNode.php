<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a named argument of a call; kind() is
 * NodeKind::NamedArgument.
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
 * use KaririCode\Parser\Core\AST\Expr\NamedArgumentNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php new Response(status: 204);';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0]->children()[1];
 *
 * assert($node instanceof NamedArgumentNode);
 * assert($node->name() === 'status' && $node->value() instanceof LiteralNode);
 * ```
 *
 * References: PHP 8.0 named arguments; ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class NamedArgumentNode extends Node
{
    public function __construct(
        private readonly string $name,
        private readonly Node   $value,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::NamedArgument;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->value];
    }
    public function name(): string
    {
        return $this->name;
    }
    public function value(): Node
    {
        return $this->value;
    }
}
