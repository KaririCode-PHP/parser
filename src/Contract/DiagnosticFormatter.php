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
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DefaultDiagnosticFormatter;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $source = '<?php $total = ;';
 * $diagnostic = (new PhpParser())->parse($source)->diagnostics->errors()[0];
 *
 * $formatter = new DefaultDiagnosticFormatter();
 * assert(str_starts_with($formatter->format($diagnostic, $source), 'Error[9601]'));
 * ```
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
