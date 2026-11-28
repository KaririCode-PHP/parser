<?php

declare(strict_types=1);

namespace KaririCode\Parser\Grammar;

use KaririCode\Parser\Contract\Grammar;
use KaririCode\Parser\Exception\ConfigurationException;

// ── Grammar Registry — SPEC-003 §P4 ──────────────────────────────────
//
// Protocol Agnostic: accepts any Grammar implementation at runtime.
// PhpGrammar is the default. Custom grammars extend the parser
// for DSLs, template languages, etc.

final class GrammarRegistry
{
    /** @var array<string, Grammar> */
    private array $grammars = [];

    public function register(Grammar $grammar): void
    {
        $id = $grammar->id();

        if (isset($this->grammars[$id])) {
            throw ConfigurationException::duplicateGrammar($id);
        }

        $this->grammars[$id] = $grammar;
    }

    public function get(string $id): ?Grammar
    {
        return $this->grammars[$id] ?? null;
    }

    public function has(string $id): bool
    {
        return isset($this->grammars[$id]);
    }

    /** @return list<Grammar> */
    public function all(): array
    {
        return array_values($this->grammars);
    }
}
