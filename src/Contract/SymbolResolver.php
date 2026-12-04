<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\Enum\SymbolKind;

// ── Symbol Resolver ──────────────────────────────────────────────────
//
// ADR-004 §4.3. Extension point for T5 (consumer-provided) symbols.
// The NameBinder queries BuiltinRegistry first, then falls back to
// this resolver for third-party extensions and framework globals.

/**
 * The extension point for symbols the built-in registry does not know:
 * third-party extensions and framework globals a host can name.
 *
 * Preconditions: names arrive as written in the source; resolvers decide on
 * case and qualification.
 *
 * Thread-safety: an implementation is queried during binding; keep it
 * read-only.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $resolver = new class implements SymbolResolver {
 *         public function resolve(string $name): ?SymbolKind { return $name === 'app' ? SymbolKind::Function_ : null; }
 *     };
 *
 * References: ADR-004 §4.3. ARFA 1.3 P4: symbols behind one contract.
 *
 * @api
 */
interface SymbolResolver
{
    public function resolve(string $name): ?SymbolKind;
}
