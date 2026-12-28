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
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DefaultDiagnosticFormatter;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $source = '<?php $total = ;';
 * $result = (new PhpParser())->parse($source);
 *
 * $formatter = new DefaultDiagnosticFormatter();
 * $line = $formatter->format($result->diagnostics->errors()[0], $source);
 * assert(str_contains($line, "Expected expression, got ';'"));
 * assert(str_ends_with($line, '(Parse)'));
 * ```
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
