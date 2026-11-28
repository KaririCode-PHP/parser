<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// ── Pipeline Pass ────────────────────────────────────────────────────
//
// ARFA 1.3 five-pass pipeline. DiagnosticBag::forPass() uses these
// for O(1) bucket lookup (ADR-007).

enum PassKind
{
    case Lex;
    case Parse;
    case Bind;
    case TypeCheck;
    case Optimize;
}
