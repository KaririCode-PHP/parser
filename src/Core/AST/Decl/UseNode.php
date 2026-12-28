<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for one imported name of a `use` statement, class,
 * function or const, with its alias; kind() is NodeKind::Use_.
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
 * use KaririCode\Parser\Core\AST\Decl\UseNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php use App\Model\Order as BaseOrder;';
 * $use = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($use instanceof UseNode);
 * assert($use->name() === 'App\Model\Order' && $use->alias() === 'BaseOrder');
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class UseNode extends Node
{
    public function __construct(
        private readonly string  $name,
        private readonly ?string $alias,
        private readonly string  $type,
        private readonly Span    $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Use_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [];
    }
    public function name(): string
    {
        return $this->name;
    }
    public function alias(): ?string
    {
        return $this->alias;
    }
    public function type(): string
    {
        return $this->type;
    }
}
