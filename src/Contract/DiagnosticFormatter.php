<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\ValueObject\Diagnostic;

interface DiagnosticFormatter
{
    public function format(Diagnostic $diagnostic, string $source): string;
}
