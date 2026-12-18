<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RecoveryBoundaryCertificationTest extends TestCase
{
    #[Test]
    public function structuralBoundariesAreNotDeletedByRepairProbe(): void
    {
        foreach (self::boundaries() as $kind) {
            $bag = new DiagnosticBag();
            $recovery = new ErrorRecovery(1);
            $boundary = self::token($kind);
            $cursor = self::cursor([$boundary, self::token(TokenKind::Semicolon)], $bag);
            $error = $recovery->recover($cursor, $bag, DiagnosticCode::MISSING_SEMICOLON, [TokenKind::Semicolon]);
            self::assertSame($boundary, $cursor->current(), $kind->name);
            self::assertSame(0, $cursor->position());
            self::assertSame(1, $recovery->remainingBudget());
            self::assertSame(DiagnosticCode::MISSING_SEMICOLON, $error->code());
            self::assertCount(1, $bag->errors());
            self::assertCount(1, $bag->all());
        }
    }

    #[Test]
    public function panicModeStopsBeforeEnclosingBoundary(): void
    {
        foreach (self::boundaries() as $kind) {
            $bag = new DiagnosticBag();
            $recovery = new ErrorRecovery(0);
            $boundary = self::token($kind);
            $cursor = self::cursor([self::token(TokenKind::Error), self::token(TokenKind::Identifier), $boundary, self::token(TokenKind::Semicolon)], $bag);
            $recovery->recover($cursor, $bag, DiagnosticCode::MISSING_SEMICOLON, [TokenKind::Semicolon]);
            self::assertSame($boundary, $cursor->current(), $kind->name);
            self::assertSame(2, $cursor->position());
            self::assertSame(0, $recovery->remainingBudget());
            self::assertCount(1, $bag->errors());
        }
    }

    #[Test]
    public function ordinaryDeletionStillUsesOneRepairAttempt(): void
    {
        $bag = new DiagnosticBag();
        $recovery = new ErrorRecovery(1);
        $separator = self::token(TokenKind::Semicolon);
        $cursor = self::cursor([self::token(TokenKind::Identifier), $separator], $bag);
        $error = $recovery->recover($cursor, $bag, DiagnosticCode::MISSING_SEMICOLON, [TokenKind::Semicolon]);
        self::assertSame(DiagnosticCode::CPCT_REPAIR, $error->code());
        self::assertSame($separator, $cursor->current());
        self::assertSame(1, $cursor->position());
        self::assertSame(0, $recovery->remainingBudget());
        self::assertCount(1, $bag->errors());
        self::assertCount(2, $bag->all());
    }

    #[Test]
    public function abandonConsumesRemainingInputWithOrWithoutDiagnosticBag(): void
    {
        foreach ([new DiagnosticBag(), null] as $bag) {
            $cursor = self::cursor([self::token(TokenKind::Identifier), self::token(TokenKind::Semicolon)], $bag);
            $node = ErrorRecovery::abandon($cursor);
            self::assertSame(DiagnosticCode::NESTING_TOO_DEEP, $node->code());
            self::assertTrue($cursor->isAtEnd());
            self::assertSame(2, $cursor->position());
            if ($bag !== null) {
                self::assertCount(1, $bag->errors());
                self::assertSame(DiagnosticCode::NESTING_TOO_DEEP, $bag->errors()[0]->code);
            }
        }
    }

    /** @param list<Token> $tokens */
    private static function cursor(array $tokens, ?DiagnosticBag $bag): TokenCursor
    {
        // The probe is only reached after repeated cursor reads; normal short
        // recovery cases finish before the checkpoint.
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static fn(): bool => true), $bag ?? new DiagnosticBag());

        return TokenCursor::fromTokens($tokens, $bag, $budget);
    }

    /** @return list<TokenKind> */
    private static function boundaries(): array
    {
        return [TokenKind::LeftBrace, TokenKind::RightBrace, TokenKind::KwElse, TokenKind::KwElseif,
            TokenKind::KwEndIf, TokenKind::KwEndWhile, TokenKind::KwEndFor, TokenKind::KwEndForeach,
            TokenKind::KwCase, TokenKind::KwDefault, TokenKind::KwEndSwitch, TokenKind::KwCatch,
            TokenKind::KwFinally, TokenKind::KwEndDeclare, TokenKind::CloseTag];
    }

    private static function token(TokenKind $kind): Token
    {
        return new Token($kind, $kind->name, Span::zero());
    }
}
