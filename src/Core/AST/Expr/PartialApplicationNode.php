<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * Closure creation from a function or method target with argument placeholders.
 *
 * Preconditions: a partial application, not an immediately executed call.
 * Thread-safety: immutable; structural children are actual stored nodes.
 * Side effects: none.
 * Example: str_replace(' ', '', ?).
 * References: PHP 8.6 partial function application; ADR-001.
 *
 * @api
 */
final class PartialApplicationNode extends Node
{
    private readonly ?string $member;
    private readonly bool $static;
    private readonly ?Node $nameExpression;

    /**
     * @param list<Node> $arguments
     * @param array{member?: string, static?: bool, nameExpression?: Node|null} $memberAccess
     */
    public function __construct(
        private readonly Node $target,
        private readonly array $arguments,
        private readonly Span $nodeSpan,
        array $memberAccess = [],
    ) {
        $this->member = $memberAccess['member'] ?? null;
        $this->static = $memberAccess['static'] ?? false;
        $this->nameExpression = $memberAccess['nameExpression'] ?? null;
    }

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::PartialApplication;
    }

    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return [$this->target, ...($this->nameExpression === null ? [] : [$this->nameExpression]), ...$this->arguments];
    }

    public function target(): Node
    {
        return $this->target;
    }

    /** @return list<Node> */
    public function arguments(): array
    {
        return $this->arguments;
    }

    public function member(): ?string
    {
        return $this->member;
    }

    public function isStatic(): bool
    {
        return $this->static;
    }

    public function nameExpression(): ?Node
    {
        return $this->nameExpression;
    }
}
