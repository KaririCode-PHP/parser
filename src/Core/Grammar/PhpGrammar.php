<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Grammar;

use KaririCode\Parser\Contract\Grammar;
use KaririCode\Parser\Enum\TokenKind;

/**
 * The grammar for PHP 8.4, 8.5 and 8.6 targets: its identifier, range and the token
 * kinds that may start a statement or an expression.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Grammar\PhpGrammar;
 * use KaririCode\Parser\Enum\TokenKind;
 *
 * $grammar = new PhpGrammar();
 *
 * assert($grammar->id() === 'php');
 * assert($grammar->isStatementLeader(TokenKind::KwIf));
 * assert(!$grammar->isExpressionLeader(TokenKind::Semicolon));
 * ```
 *
 * References: SPEC-003 §P4. ARFA 1.3 P4: grammars behind one contract.
 *
 * @api
 */
final class PhpGrammar implements Grammar
{
    /** Token kinds that begin a statement, keyed by kind name. */
    private const array STATEMENT_LEADERS = [
        TokenKind::KwIf->name => true,
        TokenKind::KwElse->name => true,
        TokenKind::KwElseif->name => true,
        TokenKind::KwWhile->name => true,
        TokenKind::KwDo->name => true,
        TokenKind::KwFor->name => true,
        TokenKind::KwForeach->name => true,
        TokenKind::KwSwitch->name => true,
        TokenKind::KwCase->name => true,
        TokenKind::KwDefault->name => true,
        TokenKind::KwBreak->name => true,
        TokenKind::KwContinue->name => true,
        TokenKind::KwReturn->name => true,
        TokenKind::KwThrow->name => true,
        TokenKind::KwTry->name => true,
        TokenKind::KwCatch->name => true,
        TokenKind::KwFinally->name => true,
        TokenKind::KwEcho->name => true,
        TokenKind::KwPrint->name => true,
        TokenKind::KwUnset->name => true,
        TokenKind::KwGlobal->name => true,
        TokenKind::KwStatic->name => true,
        TokenKind::KwGoto->name => true,
        TokenKind::KwDeclare->name => true,
        TokenKind::KwNamespace->name => true,
        TokenKind::KwUse->name => true,
        TokenKind::KwClass->name => true,
        TokenKind::KwInterface->name => true,
        TokenKind::KwTrait->name => true,
        TokenKind::KwEnum->name => true,
        TokenKind::KwFunction->name => true,
        TokenKind::KwAbstract->name => true,
        TokenKind::KwFinal->name => true,
        TokenKind::KwReadonly->name => true,
        TokenKind::LeftBrace->name => true,
        TokenKind::Semicolon->name => true,
    ];

    /** Token kinds that begin an expression, keyed by kind name. */
    private const array EXPRESSION_LEADERS = [
        TokenKind::Variable->name => true,
        TokenKind::LiteralInteger->name => true,
        TokenKind::LiteralFloat->name => true,
        TokenKind::LiteralString->name => true,
        TokenKind::Identifier->name => true,
        TokenKind::QualifiedName->name => true,
        TokenKind::FullyQualifiedName->name => true,
        TokenKind::LeftParen->name => true,
        TokenKind::LeftBracket->name => true,
        TokenKind::KwNew->name => true,
        TokenKind::KwClone->name => true,
        TokenKind::KwYield->name => true,
        TokenKind::KwYieldFrom->name => true,
        TokenKind::KwThrow->name => true,
        TokenKind::KwFn->name => true,
        TokenKind::KwFunction->name => true,
        TokenKind::KwStatic->name => true,
        TokenKind::KwMatch->name => true,
        TokenKind::KwArray->name => true,
        TokenKind::KwList->name => true,
        TokenKind::KwEmpty->name => true,
        TokenKind::KwIsset->name => true,
        TokenKind::KwEval->name => true,
        TokenKind::KwExit->name => true,
        TokenKind::KwInclude->name => true,
        TokenKind::KwIncludeOnce->name => true,
        TokenKind::KwRequire->name => true,
        TokenKind::KwRequireOnce->name => true,
        TokenKind::KwTrue->name => true,
        TokenKind::KwFalse->name => true,
        TokenKind::KwNull->name => true,
        TokenKind::Plus->name => true,
        TokenKind::Minus->name => true,
        TokenKind::BoolNot->name => true,
        TokenKind::Tilde->name => true,
        TokenKind::Increment->name => true,
        TokenKind::Decrement->name => true,
        TokenKind::At->name => true,
        TokenKind::CastInt->name => true,
        TokenKind::CastFloat->name => true,
        TokenKind::CastString->name => true,
        TokenKind::CastBool->name => true,
        TokenKind::CastArray->name => true,
        TokenKind::CastObject->name => true,
        TokenKind::MagicClass->name => true,
        TokenKind::MagicDir->name => true,
        TokenKind::MagicFile->name => true,
        TokenKind::MagicFunction->name => true,
        TokenKind::MagicLine->name => true,
        TokenKind::MagicMethod->name => true,
        TokenKind::MagicNamespace->name => true,
        TokenKind::MagicTrait->name => true,
        TokenKind::MagicProperty->name => true,
    ];

    #[\Override]
    public function id(): string
    {
        return 'php';
    }

    #[\Override]
    public function phpVersionRange(): string
    {
        return '8.4-8.6';
    }

    public function isStatementLeader(TokenKind $kind): bool
    {
        return isset(self::STATEMENT_LEADERS[$kind->name]);
    }

    public function isExpressionLeader(TokenKind $kind): bool
    {
        return isset(self::EXPRESSION_LEADERS[$kind->name]);
    }
}
