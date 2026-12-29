<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

// ── Exception: ConfigurationException ────────────────────────────────
// A parser set up wrongly (codes 9900, 9990, 9991).
// ─────────────────────────────────────────────────────────────────────

/**
 * A parser set up wrongly: a grammar registered twice under one
 * identifier, an expression parser used for closures, attributes or
 * anonymous classes without the statement context they need, or a tree
 * the printer cannot print safely.
 *
 * Implemented by the final failures DuplicateGrammarException (PS_9900),
 * MissingStatementContextException (PS_9990) and UnprintableNodeException
 * (PS_9991). Since 5.0.0 it is an interface: each failure is its own final
 * class (ADR-024), and a catch of this name keeps working.
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace.
 *
 * Thread-safety: an interface.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Grammar\GrammarRegistry;
 * use KaririCode\Parser\Core\Grammar\PhpGrammar;
 * use KaririCode\Parser\Exception\ConfigurationException;
 * use KaririCode\Parser\Exception\PsCode;
 *
 * $registry = new GrammarRegistry();
 * $registry->register(new PhpGrammar());
 *
 * try {
 *     $registry->register(new PhpGrammar());
 * } catch (ConfigurationException $e) {
 *     $refused = $e->errorCode;
 * }
 *
 * assert(isset($refused));
 * assert($refused === PsCode::GrammarDuplicateId);
 * ```
 *
 * References: ADR-011, ADR-024; KaririCode Specification 4.8.1 §8.4
 * (Configuration family). ARFA 1.3 P5: coded failures.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/README.md
 *
 * @api
 */
interface ConfigurationException extends ParserException {}
