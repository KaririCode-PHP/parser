<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST;

use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// ── Abstract AST Node ────────────────────────────────────────────────
//
// ARFA 1.3 P1: all nodes are immutable after construction.
// Every node carries a Span for IDE source-mapping and a NodeKind
// discriminator. The withAttribute() method returns a clone for
// annotations (type info, symbol bindings).

abstract class Node
{
    /** @var array<string, mixed> */
    private array $attributes = [];

    abstract public function kind(): NodeKind;

    abstract public function span(): Span;

    /** @return list<Node> */
    abstract public function children(): array;

    public function attribute(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    public function withAttribute(string $key, mixed $value): static
    {
        $clone = clone $this;
        $clone->attributes[$key] = $value;

        return $clone;
    }
}
