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
 *     $kind = $resolver->resolve('array_map'); // SymbolKind::Function_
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
