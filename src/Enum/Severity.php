<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// ── Diagnostic Severity ──────────────────────────────────────────────
//
// SPEC-001 §5. Hint does not appear in DiagnosticBag::errors() and
// does not trigger early-exit logic.

enum Severity
{
    case Error;
    case Warning;
    case Info;

    /// CPCT+ repair applied silently; actionable suggestion only.
    case Hint;
}
