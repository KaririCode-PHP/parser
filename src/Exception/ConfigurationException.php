<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── Exception: ConfigurationException ────────────────────────────────
// A parser set up wrongly (9900–9999).
// ─────────────────────────────────────────────────────────────────────

/**
 * Rejects a parser set up wrongly: a grammar registered twice under one
 * identifier, or an expression parser used for closures, attributes or
 * anonymous classes without the statement context they need.
 *
 * Preconditions: built only through its named constructors; grammar
 * identifiers come from the code that registers them.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     try {
 *         $registry->register(new PhpGrammar());
 *     } catch (ConfigurationException $e) {
 *         $duplicate = $e->errorCode === PsCode::GrammarDuplicateId;
 *     }
 *
 * References: ADR-011; Spec V4.3.3 §8.4 (Configuration family). ARFA 1.3
 * P5: coded failures.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/README.md
 *
 * @api
 */
final class ConfigurationException extends ConfigurationBase implements ParserException
{
    public static function duplicateGrammar(string $id): self
    {
        return new self(PsCode::GrammarDuplicateId, 'Grammar ' . self::quote($id) . ' is already registered in GrammarRegistry');
    }

    public static function unprintableNode(string $kind): self
    {
        return new self(PsCode::UnprintableNode, 'PrettyPrinter cannot safely print node ' . self::quote($kind));
    }

    public static function missingStatementContext(): self
    {
        return new self(PsCode::MissingStatementContext, 'ExpressionParser requires a StatementContext for closures, attributes and anonymous classes');
    }
}
