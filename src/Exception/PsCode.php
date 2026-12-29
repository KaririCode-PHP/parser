<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;

// ── Exception: PsCode ────────────────────────────────────────────────
// The exception codes of the package: block 9500–9999, prefix PS.
// ─────────────────────────────────────────────────────────────────────

/**
 * The codes of the exceptions kariricode/parser throws, in block 9500–9999
 * of the ecosystem registry under the prefix PS. Diagnostics share the
 * block: DiagnosticCode holds theirs, one hundred per pass, and a grammar
 * registered twice is both. Backed enum — ARFA 1.3 E-003 justification: the
 * ErrorCode contract of kariricode/exception reads the integer as
 * `getCode()`.
 *
 * Error code ranges:
 *   9500-9599  Lexer diagnostics
 *   9600-9699  Syntax diagnostics
 *   9700-9799  Binder diagnostics
 *   9800-9899  Type-checker diagnostics
 *   9900-9989  Grammar and plugin diagnostics and exceptions
 *   9990-9999  Pipeline exceptions
 *
 * The 4.1.0 review numbered the passes from 9000; the block moved by +500
 * before the first release because 9000–9499 belongs to other components
 * (ADR-011).
 *
 * Preconditions: a code is stable API (registry rule 4): a case is never
 * renumbered and a retired value is never reused.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Exception\PsCode;
 *
 * assert(PsCode::UnprintableNode->value === 9991);
 * assert(PsCode::prefix() === 'PS');
 * assert(PsCode::block()->first === 9500 && PsCode::block()->last === 9999);
 * ```
 *
 * References: ADR-011, SPEC-001; Spec V4.3.3 §8.4; the registry of record,
 * CODE-BLOCKS.md of kariricode/exception. ARFA 1.3 P5: stable,
 * machine-readable codes.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
enum PsCode: int implements ErrorCode
{
    case GrammarDuplicateId = 9900;
    case MissingStatementContext = 9990;
    case UnprintableNode = 9991;

    #[\Override]
    public static function prefix(): string
    {
        return 'PS';
    }

    #[\Override]
    public static function block(): CodeBlock
    {
        return new CodeBlock(9500, 9999);
    }
}
