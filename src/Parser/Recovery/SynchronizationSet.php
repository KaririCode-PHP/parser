<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser\Recovery;

use KaririCode\Parser\Enum\TokenKind;

/**
 * Lists the token kinds panic-mode recovery stops at — top level,
 * statement and expression — as maps keyed by kind name for isset().
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless; the sets are class constants.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $stop = isset(SynchronizationSet::statement()[$token->kind->name]);
 *
 * References: ADR-002 §4 (phase 2). ARFA 1.3 P1: constant data.
 */
final class SynchronizationSet
{
    /** @var array<string, true> */
    private static array $topLevel;

    /** @var array<string, true> */
    private static array $statement;

    /** @var array<string, true> */
    private static array $expression;

    private static bool $built = false;

    /** @return array<string, true> */
    public static function topLevel(): array
    {
        self::ensureBuilt();

        return self::$topLevel;
    }

    /** @return array<string, true> */
    public static function statement(): array
    {
        self::ensureBuilt();

        return self::$statement;
    }

    /** @return array<string, true> */
    public static function expression(): array
    {
        self::ensureBuilt();

        return self::$expression;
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

        self::$topLevel = $toSet(
            TokenKind::OpenTag,
            TokenKind::KwClass,
            TokenKind::KwInterface,
            TokenKind::KwTrait,
            TokenKind::KwEnum,
            TokenKind::KwFunction,
            TokenKind::KwNamespace,
            TokenKind::KwUse,
            TokenKind::Eof,
        );

        self::$statement = $toSet(
            TokenKind::Semicolon,
            TokenKind::LeftBrace,
            TokenKind::RightBrace,
            TokenKind::KwIf,
            TokenKind::KwWhile,
            TokenKind::KwFor,
            TokenKind::KwForeach,
            TokenKind::KwReturn,
            TokenKind::KwThrow,
            TokenKind::KwTry,
            TokenKind::Eof,
        );

        self::$expression = $toSet(
            TokenKind::Semicolon,
            TokenKind::RightParen,
            TokenKind::RightBracket,
            TokenKind::RightBrace,
            TokenKind::Comma,
            TokenKind::Eof,
        );
    }
}
