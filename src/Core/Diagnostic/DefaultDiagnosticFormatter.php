<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Diagnostic;

use KaririCode\Parser\Contract\DiagnosticFormatter;
use KaririCode\Parser\ValueObject\Diagnostic;

/**
 * Formats a diagnostic on one line: severity, code, message, the position
 * where its span starts — line and column counted from 1, as editors show
 * them — and the pass that reported it.
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     // Error[9601] Expected expression, got ';' (Semicolon) at 1:12 (Parse)
 *     echo (new DefaultDiagnosticFormatter())->format($diagnostic, $source);
 *
 * References: SPEC-001 §5. ARFA 1.3 P5: observable diagnostics.
 *
 * @api
 */
final class DefaultDiagnosticFormatter implements DiagnosticFormatter
{
    #[\Override]
    public function format(Diagnostic $diagnostic, string $source): string
    {
        return sprintf(
            '%s[%d] %s at %d:%d (%s)',
            $diagnostic->severity->name,
            $diagnostic->code,
            $diagnostic->message,
            $diagnostic->span->start->line,
            $diagnostic->span->start->column + 1,
            $diagnostic->pass->name,
        );
    }
}
