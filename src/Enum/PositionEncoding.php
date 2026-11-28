<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// ── Position Encoding — LSP 3.17 PositionEncodingKind ────────────────
//
// E-003 justification: backed because the values ARE the external wire
// contract of the Language Server Protocol ("utf-8" | "utf-16" |
// "utf-32"); UTF-16 is the protocol default when none is negotiated.
// Ref: microsoft.github.io/language-server-protocol/specifications/lsp/3.17/specification/#positionEncodingKind

enum PositionEncoding: string
{
    case Utf8  = 'utf-8';
    case Utf16 = 'utf-16';
    case Utf32 = 'utf-32';
}
