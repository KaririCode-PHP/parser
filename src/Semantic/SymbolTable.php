<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\Enum\BindingKind;
use KaririCode\Parser\ValueObject\Span;

// ── Symbol Table ─────────────────────────────────────────────────────
//
// Hierarchical scope chain with O(1) per-scope lookup. Each scope
// is a hash map; resolve() walks the scope stack (O(depth), where
// depth is typically ≤ 4: global → namespace → class → method).

final class SymbolTable
{
    /** @var list<array<string, array{kind: BindingKind, span: Span}>> */
    private array $scopeChain = [];

    /** @var list<string> */
    private array $scopeNames = [];

    public function __construct()
    {
        // Global scope always present
        $this->scopeChain[] = [];
        $this->scopeNames[] = '__global__';
    }

    public function define(string $name, BindingKind $kind, Span $span): void
    {
        $normalized = strtolower($name);
        $this->scopeChain[\count($this->scopeChain) - 1][$normalized] = [
            'kind' => $kind,
            'span' => $span,
        ];
    }

    public function resolve(string $name): ?BindingKind
    {
        $normalized = strtolower($name);

        // Walk from innermost to outermost scope — O(depth)
        for ($i = \count($this->scopeChain) - 1; $i >= 0; --$i) {
            if (isset($this->scopeChain[$i][$normalized])) {
                return $this->scopeChain[$i][$normalized]['kind'];
            }
        }

        return null;
    }

    public function has(string $name): bool
    {
        return $this->resolve($name) !== null;
    }

    public function hasInCurrentScope(string $name): bool
    {
        return isset($this->scopeChain[\count($this->scopeChain) - 1][strtolower($name)]);
    }

    public function enterScope(string $name): void
    {
        $this->scopeChain[] = [];
        $this->scopeNames[] = $name;
    }

    public function exitScope(): void
    {
        array_pop($this->scopeChain);
        array_pop($this->scopeNames);
    }

    public function currentScope(): string
    {
        return $this->scopeNames[\count($this->scopeNames) - 1];
    }

    public function depth(): int
    {
        return \count($this->scopeChain);
    }
}
