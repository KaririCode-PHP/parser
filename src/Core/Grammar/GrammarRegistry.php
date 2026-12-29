<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Grammar;

use KaririCode\Parser\Contract\Grammar;
use KaririCode\Parser\Exception\DuplicateGrammarException;

/**
 * Lets a tool that reads several languages keep their grammars under one
 * identifier each, PhpGrammar among them. The parser does not consult it:
 * PhpParser reads PHP and nothing else.
 *
 * Preconditions: one grammar per identifier; a second registration fails with
 * DuplicateGrammarException (PS_9900).
 *
 * Thread-safety: register() mutates the registry; register while the host
 * boots, read afterwards.
 *
 * Side effects: none beyond its own state.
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
 * assert($registry->has('php') && !$registry->has('twig'));
 * assert(count($registry->all()) === 1);
 * ```
 *
 * References: SPEC-003 §P4; ADR-011. ARFA 1.3 P4: grammars behind one
 * contract.
 *
 * @api
 */
final class GrammarRegistry
{
    /** @var array<string, Grammar> */
    private array $grammars = [];

    public function register(Grammar $grammar): void
    {
        $id = $grammar->id();

        if (isset($this->grammars[$id])) {
            throw DuplicateGrammarException::alreadyRegistered($id);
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
