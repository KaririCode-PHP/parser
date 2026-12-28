<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// ── Pipeline Pass ────────────────────────────────────────────────────
//
// ARFA 1.3 five-pass pipeline. DiagnosticBag::forPass() uses these
// for O(1) bucket lookup (ADR-007).

/**
 * The five passes of the pipeline — lex, parse, bind, type-check, optimize — by which diagnostics and timings are filed.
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
 * use KaririCode\Parser\Enum\PassKind;
 *
 * $result = (new PhpParser())->parse('<?php $total = ;');
 *
 * assert($result->diagnostics->forPass(PassKind::Parse) !== []);
 * assert($result->diagnostics->forPass(PassKind::Lex) === []);
 * ```
 *
 * References: ADR-007, ADR-009; SPEC-003 §P5. ARFA 1.3 E-003: a pure enum; timings are keyed by case name.
 *
 * @api
 */
enum PassKind
{
    case Lex;
    case Parse;
    case Bind;
    case TypeCheck;
    case Optimize;
}
