<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\Severity;

final readonly class Diagnostic
{
    public function __construct(
        public int      $code,
        public Severity $severity,
        public PassKind $pass,
        public string   $message,
        public Span     $span,
        public ?int     $cascadeOf = null,
    ) {}
}
