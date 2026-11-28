<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

use KaririCode\Parser\Diagnostic\DiagnosticCode;

// ── Parser Exception ─────────────────────────────────────────────────
//
// Base exception with semantic factory methods. Error codes in
// range 9000–9999 (SPEC-001). Factories replace throw-site
// construction per Code Quality Directive V4.0.

class ParserException extends \RuntimeException
{
    public static function internalError(string $detail): self
    {
        return new self("Internal parser error: {$detail}", 9500);
    }

    public static function unsupportedPhpVersion(string $version): self
    {
        return new self("Unsupported PHP version: {$version}", 9501);
    }

    public static function duplicateGrammar(string $id): self
    {
        return new self("Grammar '{$id}' is already registered in GrammarRegistry", DiagnosticCode::GRAMMAR_DUPLICATE_ID);
    }
}
