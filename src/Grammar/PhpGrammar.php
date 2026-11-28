<?php

declare(strict_types=1);

namespace KaririCode\Parser\Grammar;

use KaririCode\Parser\Contract\Grammar;
use KaririCode\Parser\Enum\TokenKind;

/**
 * The grammar of PHP 5 to 8.4: its identifier, version range and the token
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
 *     $leadsStatement = (new PhpGrammar())->isStatementLeader(TokenKind::KwIf);
 *
 * References: SPEC-003 §P4. ARFA 1.3 P4: grammars behind one contract.
 */
final class PhpGrammar implements Grammar
{
    /** @var array<string, true> Statement-leading tokens */
    private static array $statementLeaders = [];

    /** @var array<string, true> Expression-leading tokens */
    private static array $expressionLeaders = [];

    private static bool $built = false;

    #[\Override]
    public function id(): string
    {
        return 'php';
    }

    #[\Override]
    public function phpVersionRange(): string
    {
        return '5.0-8.4';
    }

    public function isStatementLeader(TokenKind $kind): bool
    {
        self::ensureBuilt();

        return isset(self::$statementLeaders[$kind->name]);
    }

    public function isExpressionLeader(TokenKind $kind): bool
    {
        self::ensureBuilt();

        return isset(self::$expressionLeaders[$kind->name]);
    }

    private static function ensureBuilt(): void
    {
        if (self::$built) {
            return;
        }

        self::$built = true;

        $toSet = static fn(TokenKind ...$kinds): array => array_fill_keys(
            array_map(static fn(TokenKind $k) => $k->name, $kinds),
            true,
        );

        self::$statementLeaders = $toSet(
            TokenKind::KwIf,
            TokenKind::KwElse,
            TokenKind::KwElseif,
            TokenKind::KwWhile,
            TokenKind::KwDo,
            TokenKind::KwFor,
            TokenKind::KwForeach,
            TokenKind::KwSwitch,
            TokenKind::KwCase,
            TokenKind::KwDefault,
            TokenKind::KwBreak,
            TokenKind::KwContinue,
            TokenKind::KwReturn,
            TokenKind::KwThrow,
            TokenKind::KwTry,
            TokenKind::KwCatch,
            TokenKind::KwFinally,
            TokenKind::KwEcho,
            TokenKind::KwPrint,
            TokenKind::KwUnset,
            TokenKind::KwGlobal,
            TokenKind::KwStatic,
            TokenKind::KwGoto,
            TokenKind::KwDeclare,
            TokenKind::KwNamespace,
            TokenKind::KwUse,
            TokenKind::KwClass,
            TokenKind::KwInterface,
            TokenKind::KwTrait,
            TokenKind::KwEnum,
            TokenKind::KwFunction,
            TokenKind::KwAbstract,
            TokenKind::KwFinal,
            TokenKind::KwReadonly,
            TokenKind::LeftBrace,
            TokenKind::Semicolon,
        );

        self::$expressionLeaders = $toSet(
            TokenKind::Variable,
            TokenKind::LiteralInteger,
            TokenKind::LiteralFloat,
            TokenKind::LiteralString,
            TokenKind::Identifier,
            TokenKind::QualifiedName,
            TokenKind::FullyQualifiedName,
            TokenKind::LeftParen,
            TokenKind::LeftBracket,
            TokenKind::KwNew,
            TokenKind::KwClone,
            TokenKind::KwYield,
            TokenKind::KwYieldFrom,
            TokenKind::KwThrow,
            TokenKind::KwFn,
            TokenKind::KwFunction,
            TokenKind::KwStatic,
            TokenKind::KwMatch,
            TokenKind::KwArray,
            TokenKind::KwList,
            TokenKind::KwEmpty,
            TokenKind::KwIsset,
            TokenKind::KwEval,
            TokenKind::KwExit,
            TokenKind::KwInclude,
            TokenKind::KwIncludeOnce,
            TokenKind::KwRequire,
            TokenKind::KwRequireOnce,
            TokenKind::KwTrue,
            TokenKind::KwFalse,
            TokenKind::KwNull,
            TokenKind::Plus,
            TokenKind::Minus,
            TokenKind::BoolNot,
            TokenKind::Tilde,
            TokenKind::Increment,
            TokenKind::Decrement,
            TokenKind::At,
            TokenKind::CastInt,
            TokenKind::CastFloat,
            TokenKind::CastString,
            TokenKind::CastBool,
            TokenKind::CastArray,
            TokenKind::CastObject,
            TokenKind::MagicClass,
            TokenKind::MagicDir,
            TokenKind::MagicFile,
            TokenKind::MagicFunction,
            TokenKind::MagicLine,
            TokenKind::MagicMethod,
            TokenKind::MagicNamespace,
            TokenKind::MagicTrait,
            TokenKind::MagicProperty,
        );
    }
}
