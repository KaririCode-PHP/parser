<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// ── Diagnostic Severity ──────────────────────────────────────────────
//
// SPEC-001 §5. Hint does not appear in DiagnosticBag::errors() and
// does not trigger early-exit logic.

/**
 * The severity of a diagnostic: error, warning, info, or a hint that never counts as an error.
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
 * use KaririCode\Parser\Enum\Severity;
 *
 * $diagnostic = (new PhpParser())->parse('<?php $total = ;')->diagnostics->all()[0];
 *
 * assert($diagnostic->severity === Severity::Error);
 * ```
 *
 * References: SPEC-001 §5. ARFA 1.3 E-003: a pure enum.
 *
 * @api
 */
enum Severity
{
    case Error;
    case Warning;
    case Info;

    /// CPCT+ repair applied silently; actionable suggestion only.
    case Hint;
}
