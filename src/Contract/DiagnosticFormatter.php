<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\ValueObject\Diagnostic;

/**
 * Turns one diagnostic into text for a log, a terminal or a CI
 * annotation.
 *
 * Preconditions: `$source` is the text the diagnostic's span points into.
 *
 * Thread-safety: an implementation keeps no state between calls.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     echo (new DefaultDiagnosticFormatter())->format($diagnostic, $source);
 *
 * References: SPEC-001 §5 (severity levels). ARFA 1.3 P5: observable
 * diagnostics.
 *
 * @api
 */
interface DiagnosticFormatter
{
    public function format(Diagnostic $diagnostic, string $source): string;
}
