<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Decl;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a trait alias rule, `[T::]method as [modifier]
 * [alias];`: a method of a used trait under another name, another
 * visibility, or final; kind() is NodeKind::TraitAlias.
 *
 * Preconditions: built by the parser inside a TraitUseNode; at most one of
 * visibility and final is set, and an alias or a modifier is present.
 *
 * Thread-safety: immutable; withAttribute() returns an annotated copy.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     use Waves { Waves::greet as protected wave; }
 *
 * References: php.net, "Traits" (changing method visibility); RFC "Allow
 * final modifier on method from trait" (PHP 8.3); ADR-012. ARFA 1.3 P1:
 * immutable state.
 *
 * @api
 */
final class TraitAliasNode extends Node
{
    public function __construct(
        private readonly ?Node       $trait,
        private readonly string      $method,
        private readonly ?Visibility $visibility,
        private readonly bool        $isFinal,
        private readonly ?string     $alias,
        private readonly Span        $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::TraitAlias;
    }

    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return $this->trait === null ? [] : [$this->trait];
    }

    public function trait(): ?Node
    {
        return $this->trait;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function visibility(): ?Visibility
    {
        return $this->visibility;
    }

    public function isFinal(): bool
    {
        return $this->isFinal;
    }

    public function alias(): ?string
    {
        return $this->alias;
    }
}
