<?php

declare(strict_types=1);

namespace KaririCode\Parser\Diagnostic;

use KaririCode\Parser\Contract\DiagnosticFormatter;
use KaririCode\Parser\ValueObject\Diagnostic;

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
            $diagnostic->span->start->column,
            $diagnostic->pass->name,
        );
    }
}
