<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\Enum\BindingKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * Holds the scopes of one bind pass: the global scope and a stack of
 * nested scopes (namespace, class, function), each a hash map from name to
 * binding kind; resolve() looks from the innermost scope outwards.
 *
 * Preconditions: enterScope() and exitScope() are paired; an exitScope()
 * without a matching enterScope() leaves the global scope in place.
 *
 * Thread-safety: mutable; one table per bind pass.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $table->define('Foo', BindingKind::Class_, $span);
 *     $kind = $table->resolve('Foo');
 *
 * References: SPEC-001 §4.3; ADR-004. ARFA 1.3 P3: lookups bounded by scope
 * depth.
 */
final class SymbolTable
{
    private const string GLOBAL_SCOPE = '__global__';

    /** @var array<string, array{kind: BindingKind, span: Span}> lower-cased name => binding */
    private array $globalScope = [];

    /** @var list<array{name: string, symbols: array<string, array{kind: BindingKind, span: Span}>}> innermost last */
    private array $scopes = [];

    public function define(string $name, BindingKind $kind, Span $span): void
    {
        $binding = ['kind' => $kind, 'span' => $span];
        $scope   = array_pop($this->scopes);

        if ($scope === null) {
            $this->globalScope[strtolower($name)] = $binding;

            return;
        }

        $scope['symbols'][strtolower($name)] = $binding;
        $this->scopes[] = $scope;
    }

    public function resolve(string $name): ?BindingKind
    {
        $normalized = strtolower($name);

        // Walk from innermost to outermost scope — O(depth)
        for ($i = \count($this->scopes) - 1; $i >= 0; --$i) {
            if (isset($this->scopes[$i]['symbols'][$normalized])) {
                return $this->scopes[$i]['symbols'][$normalized]['kind'];
            }
        }

        return $this->globalScope[$normalized]['kind'] ?? null;
    }

    public function has(string $name): bool
    {
        return $this->resolve($name) !== null;
    }

    public function hasInCurrentScope(string $name): bool
    {
        $last    = array_key_last($this->scopes);
        $symbols = $last === null ? $this->globalScope : $this->scopes[$last]['symbols'];

        return isset($symbols[strtolower($name)]);
    }

    public function enterScope(string $name): void
    {
        $this->scopes[] = ['name' => $name, 'symbols' => []];
    }

    /** The global scope is never left: an unbalanced exitScope() keeps it. */
    public function exitScope(): void
    {
        array_pop($this->scopes);
    }

    public function currentScope(): string
    {
        $last = array_key_last($this->scopes);

        return $last === null ? self::GLOBAL_SCOPE : $this->scopes[$last]['name'];
    }

    /** Scopes in the chain, the global one included. */
    public function depth(): int
    {
        return 1 + \count($this->scopes);
    }
}
