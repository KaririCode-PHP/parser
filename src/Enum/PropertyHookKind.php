<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// ── Property Hook Kind ───────────────────────────────────────────────
//
// ADR-003 §3.1. Three cases cover all PHP 8.4 property hook forms.

enum PropertyHookKind
{
    case Get;

    /// &get — returns reference to backing field.
    case GetByRef;

    case Set;
}
