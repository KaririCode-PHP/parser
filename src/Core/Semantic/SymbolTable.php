<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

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
 * ```php
 * use KaririCode\Parser\Core\Semantic\SymbolTable;
 * use KaririCode\Parser\Enum\BindingKind;
 * use KaririCode\Parser\ValueObject\Position;
 * use KaririCode\Parser\ValueObject\Span;
 *
 * $span = new Span(new Position(1, 0, 0), new Position(1, 5, 5));
 * $table = new SymbolTable();
 * $table->define('Order', BindingKind::Class_, $span);
 * $table->enterScope('total');
 * $table->define('$sum', BindingKind::Variable, $span);
 *
 * assert($table->resolve('order') === BindingKind::Class_);
 * assert($table->has('$sum'));
 * $table->exitScope();
 * assert(!$table->has('$sum'));
 * ```
 *
 * References: SPEC-001 §4.3; ADR-004. ARFA 1.3 P3: lookups bounded by scope
 * depth.
 *
 * @api
 */
final class SymbolTable
{
    private const string GLOBAL_SCOPE = '__global__';

    /** @var array<string, array{kind: BindingKind, span: Span}> lower-cased name => binding */
    private array $globalScope = [];

    /** @var array<string, BindingKind> category-qualified keys */
    private array $typedGlobalScope = [];

    /** @var list<array{name: string, symbols: array<string, array{kind: BindingKind, span: Span}>, typed: array<string, BindingKind>}> innermost last */
    private array $scopes = [];

    public function define(string $name, BindingKind $kind, Span $span): void
    {
        $binding = ['kind' => $kind, 'span' => $span];
        $scope   = array_pop($this->scopes);
        $typedKey = self::typedKey($name, $kind);

        if ($scope === null) {
            $this->globalScope[strtolower($name)] = $binding;
            $this->typedGlobalScope[$typedKey] = $kind;

            return;
        }

        $scope['symbols'][strtolower($name)] = $binding;
        $scope['typed'][$typedKey] = $kind;
        $this->scopes[] = $scope;
    }

    /**
     * Record a binding only in the category-aware index. This permits
     * incremental binder migration without changing legacy lookup results.
     */
    public function defineTyped(string $name, BindingKind $kind): void
    {
        $key = self::typedKey($name, $kind);
        $scope = array_pop($this->scopes);

        if ($scope === null) {
            $this->typedGlobalScope[$key] = $kind;

            return;
        }

        $scope['typed'][$key] = $kind;
        $this->scopes[] = $scope;
    }

    public function resolve(string $name): ?BindingKind
    {
        $normalized = strtolower($name);

        // Walk from innermost to outermost scope — O(depth)
        for ($i = \count($this->scopes) - 1; isset($this->scopes[$i]); --$i) {
            if (isset($this->scopes[$i]['symbols'][$normalized])) {
                return $this->scopes[$i]['symbols'][$normalized]['kind'];
            }
        }

        return $this->globalScope[$normalized]['kind'] ?? null;
    }

    /**
     * Category-aware lookup of a name already resolved to the relevant scope.
     * Class-like kinds share a namespace, as do variables and parameters.
     * Generic UseImport entries remain separate: callers must resolve import
     * aliases with the appropriate lexical resolver. Legacy resolve() is
     * unchanged and must not be used as proof of PHP name identity.
     */
    public function resolveTyped(string $name, BindingKind $category): ?BindingKind
    {
        $key = self::typedKey($name, $category);

        for ($i = \count($this->scopes) - 1; isset($this->scopes[$i]); --$i) {
            if (isset($this->scopes[$i]['typed'][$key])) {
                return $this->scopes[$i]['typed'][$key];
            }
        }

        return $this->typedGlobalScope[$key] ?? null;
    }

    public function hasTypedInCurrentScope(string $name, BindingKind $category): bool
    {
        $last = array_key_last($this->scopes);
        $symbols = $last === null ? $this->typedGlobalScope : $this->scopes[$last]['typed'];

        return isset($symbols[self::typedKey($name, $category)]);
    }

    private static function typedKey(string $name, BindingKind $kind): string
    {
        return match ($kind) {
            BindingKind::Class_, BindingKind::Interface_, BindingKind::Trait_, BindingKind::Enum_ => 'class:' . strtolower($name),
            BindingKind::Function_ => 'function:' . strtolower($name),
            BindingKind::Variable, BindingKind::Parameter => 'local:' . $name,
            BindingKind::Constant => 'constant:' . self::constantName($name),
            BindingKind::Namespace_ => 'namespace:' . strtolower($name),
            BindingKind::Label => 'label:' . $name,
            BindingKind::UseImport => 'import:' . strtolower($name),
        };
    }

    private static function constantName(string $name): string
    {
        $separator = strrpos($name, '\\');

        return $separator === false ? $name
            : strtolower(substr(string: $name, offset: 0, length: $separator)) . substr(string: $name, offset: $separator);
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
        $this->scopes[] = ['name' => $name, 'symbols' => [], 'typed' => []];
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
