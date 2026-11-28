<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PassKind;

final readonly class ParseResult
{
    /** @param array<string, float> $passTimings */
    public function __construct(
        public ?Node         $ast,
        public DiagnosticBag $diagnostics,
        public array         $passTimings = [],
    ) {}

    public function hasErrors(): bool
    {
        return $this->diagnostics->errors() !== [];
    }

    public function timing(PassKind $pass): float
    {
        return $this->passTimings[$pass->name] ?? 0.0;
    }
}
