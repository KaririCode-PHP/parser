<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * The kind of a symbol the built-in registry or a host resolver knows: function, class-like or constant.
 *
 * Preconditions: none.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Contract\SymbolResolver;
 * use KaririCode\Parser\Core\Semantic\NameBinder;
 * use KaririCode\Parser\Enum\SymbolKind;
 *
 * $host = new class implements SymbolResolver {
 *     public function resolve(string $name): ?SymbolKind
 *     {
 *         return $name === 'money_format_brl' ? SymbolKind::Function_ : null;
 *     }
 * };
 *
 * $binder = new NameBinder($host);
 *
 * assert($binder->isKnownSymbolOfKind('money_format_brl', SymbolKind::Function_));
 * assert(!$binder->isKnownSymbolOfKind('money_format_brl', SymbolKind::Class_));
 * ```
 *
 * References: ADR-004. ARFA 1.3 E-003: a pure enum.
 *
 * @api
 */
enum SymbolKind
{
    case Function_;
    case Class_;
    case Interface_;
    case Trait_;
    case Enum_;
    case Constant;
}
