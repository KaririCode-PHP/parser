<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ErrorRecoveryContractTest extends TestCase
{
    /** @return array<string, array{list<TokenKind>, string, int}> */
    public static function deleteProbes(): array
    {
        return [
            'clean three shifts' => [[TokenKind::Identifier, TokenKind::Identifier, TokenKind::Identifier], 'Repaired (delete)', 1],
            'error in first shift' => [[TokenKind::Error, TokenKind::Identifier, TokenKind::Identifier], 'Unrecoverable', 6],
            'error in third shift' => [[TokenKind::Identifier, TokenKind::Identifier, TokenKind::Error], 'Unrecoverable', 6],
            'error beyond the three shifts' => [[TokenKind::Identifier, TokenKind::Identifier, TokenKind::Identifier, TokenKind::Error], 'Repaired (delete)', 1],
            'EOF terminates successful probe' => [[], 'Repaired (delete)', 1],
        ];
    }

    /** @param list<TokenKind> $following */
    #[DataProvider('deleteProbes')]
    #[Test]
    public function deleteProbeHasAnExactThreeTokenHorizon(array $following, string $message, int $position): void
    {
        $kinds = [TokenKind::Comma, TokenKind::Variable, ...$following];
        if ($following !== []) {
            $kinds[] = TokenKind::Semicolon;
        }
        $bag = new DiagnosticBag();
        $cursor = TokenCursor::fromTokens(self::tokens($kinds), $bag);
        $recovery = new ErrorRecovery(budget: 1);
        $node = $recovery->recover(cursor: $cursor, bag: $bag, code: DiagnosticCode::UNEXPECTED_TOKEN, expected: [TokenKind::Variable]);

        self::assertSame($message, $node->message());
        self::assertSame($position, $cursor->position());
        self::assertSame(0, $recovery->remainingBudget());
        self::assertSame(DiagnosticCode::UNEXPECTED_TOKEN, $bag->errors()[0]->code);
        self::assertSame([TokenKind::Variable], $node->expected());
        self::assertSame($message === 'Repaired (delete)' ? DiagnosticCode::CPCT_REPAIR : DiagnosticCode::UNEXPECTED_TOKEN, $node->code());
    }

    #[Test]
    public function insertPreservesTheNextStatementAndConsumesOnlyOneRepairCredit(): void
    {
        $bag = new DiagnosticBag();
        $tokens = [self::token(kind: TokenKind::Variable, line: 1, offset: 0), ...self::tokens([TokenKind::KwEcho, TokenKind::LiteralInteger, TokenKind::Semicolon], 2)];
        $cursor = TokenCursor::fromTokens($tokens, $bag);
        $cursor->consume();
        $recovery = new ErrorRecovery(budget: 1);
        $node = $recovery->recover(cursor: $cursor, bag: $bag, code: DiagnosticCode::UNEXPECTED_TOKEN, expected: [TokenKind::Semicolon]);

        self::assertSame('Repaired (insert)', $node->message());
        self::assertSame(1, $cursor->position());
        self::assertSame(TokenKind::KwEcho, $cursor->current()->kind);
        self::assertSame(0, $recovery->remainingBudget());
        self::assertSame(Severity::Hint, $bag->all()[1]->severity);
        self::assertSame(DiagnosticCode::CPCT_REPAIR, $bag->all()[1]->code);
        self::assertSame($tokens[1]->span, $node->span());

        $second = $recovery->recover(cursor: $cursor, bag: $bag, code: DiagnosticCode::UNEXPECTED_TOKEN, expected: [TokenKind::Semicolon]);
        self::assertSame('Unrecoverable', $second->message());
        self::assertSame(0, $recovery->remainingBudget());
        self::assertTrue($cursor->isAtEnd());
    }

    #[Test]
    public function panicRecoveryDoesNotConsumeClosingBraceOrSpendCreditWithoutExpectedKinds(): void
    {
        $bag = new DiagnosticBag();
        $cursor = TokenCursor::fromTokens(self::tokens([TokenKind::Comma, TokenKind::RightBrace, TokenKind::KwReturn]), $bag);
        $recovery = new ErrorRecovery(budget: 1);
        $node = $recovery->recover(cursor: $cursor, bag: $bag, code: DiagnosticCode::UNEXPECTED_TOKEN);

        self::assertSame('Unrecoverable', $node->message());
        self::assertSame(TokenKind::RightBrace, $cursor->current()->kind);
        self::assertSame(1, $cursor->position());
        self::assertSame(1, $recovery->remainingBudget());
        $bag->error(DiagnosticCode::UNEXPECTED_TOKEN, PassKind::Parse, 'cascade', $node->span());
        self::assertSame(Severity::Info, $bag->all()[1]->severity);
        self::assertSame(DiagnosticCode::UNEXPECTED_TOKEN, $bag->all()[1]->cascadeOf);
    }

    /**
     * @param list<TokenKind> $kinds
     * @return list<Token>
     */
    private static function tokens(array $kinds, int $line = 1): array
    {
        $tokens = [];
        foreach ($kinds as $i => $kind) {
            $tokens[] = self::token(kind: $kind, line: $line, offset: $i + $line - 1);
        }

        return $tokens;
    }

    private static function token(TokenKind $kind, int $line, int $offset): Token
    {
        return new Token(kind: $kind, lexeme: $kind->name, span: new Span(new Position($line, 0, $offset), new Position($line, 1, $offset + 1)));
    }
}
