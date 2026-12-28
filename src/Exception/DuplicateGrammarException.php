<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── Exception: DuplicateGrammarException ─────────────────────────────
// A grammar registered twice under one identifier (code 9900).
// ─────────────────────────────────────────────────────────────────────

/**
 * A GrammarRegistry already holds a grammar under the identifier another
 * one was registered with. The code that registers grammars set it up, so
 * only a change of that code fixes it (E-076).
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4): a
 * kariricode/contract Configuration failure, code PS_9900
 * (PsCode::GrammarDuplicateId). Its private constructor fixes the code;
 * each named constructor states one rule. It implements
 * ConfigurationException, so a catch of that name takes it with the other
 * failures of the parser's setup.
 *
 * Preconditions: built only by its named constructors; the identifier is
 * the one the registering code chose, quoted, and typed data.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Grammar\GrammarRegistry;
 * use KaririCode\Parser\Core\Grammar\PhpGrammar;
 * use KaririCode\Parser\Exception\DuplicateGrammarException;
 *
 * $registry = new GrammarRegistry();
 * $registry->register(new PhpGrammar());
 *
 * try {
 *     $registry->register(new PhpGrammar());
 * } catch (DuplicateGrammarException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->grammarId === (new PhpGrammar())->id());
 * assert($refused->getCode() === 9900);
 * ```
 *
 * References: ADR-011, ADR-024; KaririCode Specification 4.8.1 §8.4.
 *
 * @see https://github.com/KaririCode-PHP/exception
 *
 * @api
 */
final class DuplicateGrammarException extends ConfigurationBase implements ConfigurationException
{
    /** The identifier the grammar was registered under. */
    public private(set) string $grammarId = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: PsCode::GrammarDuplicateId, message: $message);
    }

    public static function alreadyRegistered(string $id): self
    {
        $failure = new self('Grammar ' . self::quote($id) . ' is already registered in GrammarRegistry');
        $failure->grammarId = $id;

        return $failure;
    }
}
