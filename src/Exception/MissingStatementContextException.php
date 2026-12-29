<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── Exception: MissingStatementContextException ──────────────────────
// An expression parser without the statement context it needs (9990).
// ─────────────────────────────────────────────────────────────────────

/**
 * An ExpressionParser reached a closure, an attribute or an anonymous
 * class, which hold statements, without the StatementContext that parses
 * them. The code that built the parser left it out, so only a change of
 * that code fixes it (E-076).
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4): a
 * kariricode/contract Configuration failure, code PS_9990
 * (PsCode::MissingStatementContext). Its private constructor fixes the
 * code; each named constructor states one rule. It implements
 * ConfigurationException, so a catch of that name takes it with the other
 * failures of the parser's setup.
 *
 * Preconditions: built only by its named constructors.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Lexer\PhpLexer;
 * use KaririCode\Parser\Core\Parser\Pratt\ExpressionParser;
 * use KaririCode\Parser\Enum\TokenKind;
 * use KaririCode\Parser\Exception\MissingStatementContextException;
 * use KaririCode\Parser\Exception\PsCode;
 *
 * $tokens = (new PhpLexer())->stream('<?php fn() => 1', new DiagnosticBag());
 * $tokens->match(TokenKind::OpenTag);
 *
 * try {
 *     (new ExpressionParser())->parse($tokens);   // no StatementContext for the closure
 * } catch (MissingStatementContextException $e) {
 *     $refused = $e->errorCode;
 * }
 *
 * assert(isset($refused));
 * assert($refused === PsCode::MissingStatementContext);
 * ```
 *
 * References: ADR-011, ADR-024; KaririCode Specification 4.8.1 §8.4.
 *
 * @see https://github.com/KaririCode-PHP/exception
 *
 * @api
 */
final class MissingStatementContextException extends ConfigurationBase implements ConfigurationException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: PsCode::MissingStatementContext, message: $message);
    }

    public static function inExpressionParser(): self
    {
        return new self('ExpressionParser requires a StatementContext for closures, attributes and anonymous classes');
    }
}
