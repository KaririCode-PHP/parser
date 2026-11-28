<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Token\TokenCursor;

interface Lexer
{
    public function stream(string $source, ?DiagnosticBag $bag = null): TokenCursor;
}
