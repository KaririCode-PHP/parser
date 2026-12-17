<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser\Recovery;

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
 * References: ADR-002 (Decision, phase 2). ARFA 1.3 P1: constant data.
 *
 * @internal
 */
final class SynchronizationSet
{
    private const array TOP_LEVEL = [
        TokenKind::OpenTag->name => true,
        TokenKind::KwClass->name => true,
        TokenKind::KwInterface->name => true,
        TokenKind::KwTrait->name => true,
        TokenKind::KwEnum->name => true,
        TokenKind::KwFunction->name => true,
        TokenKind::KwNamespace->name => true,
        TokenKind::KwUse->name => true,
        TokenKind::Eof->name => true,
    ];

    // These tokens belong to the surrounding statement or PHP region.
    // Repair probes must not delete them, even before an expected semicolon.
    private const array STATEMENT_BOUNDARIES = [
        TokenKind::LeftBrace->name => true,
        TokenKind::RightBrace->name => true,
        TokenKind::KwElse->name => true,
        TokenKind::KwElseif->name => true,
        TokenKind::KwEndIf->name => true,
        TokenKind::KwEndWhile->name => true,
        TokenKind::KwEndFor->name => true,
        TokenKind::KwEndForeach->name => true,
        TokenKind::KwCase->name => true,
        TokenKind::KwDefault->name => true,
        TokenKind::KwEndSwitch->name => true,
        TokenKind::KwCatch->name => true,
        TokenKind::KwFinally->name => true,
        TokenKind::KwEndDeclare->name => true,
        TokenKind::CloseTag->name => true,
    ];

    private const array STATEMENT = [
        TokenKind::Semicolon->name => true,
        ...self::STATEMENT_BOUNDARIES,
        TokenKind::KwIf->name => true,
        TokenKind::KwWhile->name => true,
        TokenKind::KwFor->name => true,
        TokenKind::KwForeach->name => true,
        TokenKind::KwReturn->name => true,
        TokenKind::KwThrow->name => true,
        TokenKind::KwTry->name => true,
        TokenKind::Eof->name => true,
    ];

    private const array EXPRESSION = [
        TokenKind::Semicolon->name => true,
        TokenKind::RightParen->name => true,
        TokenKind::RightBracket->name => true,
        TokenKind::RightBrace->name => true,
        TokenKind::Comma->name => true,
        TokenKind::Eof->name => true,
    ];

    /** @return array<string, true> */
    public static function topLevel(): array
    {
        return self::TOP_LEVEL;
    }

    /** @return array<string, true> */
    public static function statement(): array
    {
        return self::STATEMENT;
    }

    public static function isStatementBoundary(TokenKind $kind): bool
    {
        return isset(self::STATEMENT_BOUNDARIES[$kind->name]);
    }

    /** @return array<string, true> */
    public static function expression(): array
    {
        return self::EXPRESSION;
    }
}
