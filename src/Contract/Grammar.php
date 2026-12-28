<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

// ── Grammar ──────────────────────────────────────────────────────────
//
// SPEC-003 §P4 (Protocol Agnostic). GrammarRegistry accepts any
// implementation; PhpGrammar is the default for PHP 8.4/8.5 targets.

/**
 * A grammar the registry can hold: an identifier and its target version range.
 * The range describes supported targets, not exhaustive syntax conformance.
 *
 * Preconditions: identifiers are unique per registry; registering one twice
 * fails with DuplicateGrammarException (PS_9900).
 *
 * Thread-safety: an implementation is immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Grammar\GrammarRegistry;
 * use KaririCode\Parser\Core\Grammar\PhpGrammar;
 *
 * $registry = new GrammarRegistry();
 * $registry->register(new PhpGrammar());
 *
 * $grammar = $registry->get('php');
 * assert($grammar !== null && $grammar->id() === 'php');
 * assert($grammar->phpVersionRange() !== '');
 * ```
 *
 * References: SPEC-003 §P4; ADR-011. ARFA 1.3 P4: grammars behind one
 * contract.
 *
 * @api
 */
interface Grammar
{
    public function id(): string;

    public function phpVersionRange(): string;
}
