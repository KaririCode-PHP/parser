<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// ── Position Encoding — LSP 3.17 PositionEncodingKind ────────────────
//
// E-003 justification: backed because the values ARE the external wire
// contract of the Language Server Protocol ("utf-8" | "utf-16" |
// "utf-32"); UTF-16 is the protocol default when none is negotiated.
// Ref: microsoft.github.io/language-server-protocol/specifications/lsp/3.17/specification/#positionEncodingKind

/**
 * The code units LSP positions count — UTF-8, UTF-16 or UTF-32 — with UTF-16 the protocol default.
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
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\PositionEncoding;
 * use KaririCode\Parser\Integration\LspDiagnosticBridge;
 *
 * $source = "<?php 'café'; )";
 * $bag = (new PhpParser())->parse($source)->diagnostics;
 * $lsp = new LspDiagnosticBridge();
 *
 * $utf8  = $lsp->toLsp($bag, $source, PositionEncoding::Utf8)[0]['range']['start']['character'];
 * $utf16 = $lsp->toLsp($bag, $source)[0]['range']['start']['character'];
 *
 * assert($utf8 === $utf16 + 1);   // é takes two bytes and one UTF-16 code unit
 * ```
 *
 * References: LSP 3.17 PositionEncodingKind. ARFA 1.3 E-003: backed, because the values are the protocol's wire contract.
 *
 * @api
 */
enum PositionEncoding: string
{
    case Utf8  = 'utf-8';
    case Utf16 = 'utf-16';
    case Utf32 = 'utf-32';
}
