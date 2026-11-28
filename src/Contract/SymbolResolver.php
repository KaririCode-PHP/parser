<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\Enum\SymbolKind;

// ── Symbol Resolver ──────────────────────────────────────────────────
//
// ADR-004 §4.3. Extension point for T5 (consumer-provided) symbols.
// The NameBinder queries BuiltinRegistry first, then falls back to
// this resolver for third-party extensions and framework globals.

interface SymbolResolver
{
    public function resolve(string $name): ?SymbolKind;
}
