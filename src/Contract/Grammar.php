<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

// ── Grammar ──────────────────────────────────────────────────────────
//
// SPEC-003 §P4 (Protocol Agnostic). GrammarRegistry accepts any
// implementation; PhpGrammar is the default for PHP 5–8.4.

interface Grammar
{
    public function id(): string;

    public function phpVersionRange(): string;
}
