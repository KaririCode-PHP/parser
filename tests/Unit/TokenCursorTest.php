<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Attribute\ParseWith;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[ParseWith(grammar: 'php', phpVersion: '8.4')]
final class TokenCursorTest extends TestCase
{
    #[Test]
    public function peekConsumeAndPreviousWalkTheStream(): void
    {
        $cursor = (new PhpLexer())->stream('<?php $a = 1;');

        self::assertSame(TokenKind::Eof, $cursor->previous()->kind, 'nothing consumed yet');
        self::assertSame(TokenKind::OpenTag, $cursor->current()->kind);
        self::assertSame(TokenKind::Assign, $cursor->peek(2)->kind);
        self::assertSame(TokenKind::Eof, $cursor->peek(50)->kind);
        self::assertSame(0, $cursor->position());

        self::assertSame(TokenKind::OpenTag, $cursor->consume()->kind);
        self::assertSame(TokenKind::OpenTag, $cursor->previous()->kind);
        self::assertTrue($cursor->check(TokenKind::Variable));
        self::assertFalse($cursor->check(TokenKind::Assign));
        self::assertNull($cursor->match(TokenKind::Assign));
        self::assertSame('$a', $cursor->match(TokenKind::Variable)?->lexeme);
        self::assertSame(2, $cursor->position());
        self::assertFalse($cursor->isAtEnd());

        while (!$cursor->isAtEnd()) {
            $cursor->consume();
        }

        self::assertSame(TokenKind::Eof, $cursor->consume()->kind, 'Eof repeats past the end');
    }

    #[Test]
    public function forwardOnlyCursorKeepsBoundedHistoryAndAbsolutePositions(): void
    {
        $lexer = new PhpLexer();
        $cursor = new TokenCursor(generator: $lexer->tokens('<?php ' . str_repeat('echo 1;', 2000)), retainHistory: false);
        $cursor->consume();

        for ($i = 0; $i < 6000; ++$i) {
            $next = $cursor->current();
            $cursor->peek(4);
            self::assertSame($next, $cursor->consume());
            self::assertSame($next, $cursor->previous());
            self::assertSame($i + 2, $cursor->position());
            self::assertLessThanOrEqual(6, $cursor->bufferedCount());
        }

        self::assertTrue($cursor->isAtEnd());
        self::assertSame(TokenKind::Eof, $cursor->peek(-10)->kind);
        self::assertSame(TokenKind::Eof, $cursor->peek(100)->kind);
    }

    #[Test]
    public function forwardOnlyCursorPinsNestedMarksAndReleasesOnCommit(): void
    {
        $cursor = new TokenCursor(generator: (new PhpLexer())->tokens('<?php $a = 1; $b = 2;'), retainHistory: false);
        $cursor->consume();
        $outer = $cursor->mark();
        $cursor->consume();
        $inner = $cursor->mark();
        $cursor->consume();
        $cursor->consume();

        $cursor->restore($inner);
        self::assertSame(TokenKind::Assign, $cursor->current()->kind);
        self::assertSame('$a', $cursor->previous()->lexeme);

        $cursor->restore($outer);
        self::assertSame('$a', $cursor->current()->lexeme);
        self::assertSame(TokenKind::OpenTag, $cursor->previous()->kind);

        $cursor->mark();
        $cursor->consume();
        $cursor->consume();
        $cursor->consume();
        $cursor->commit();

        self::assertSame(TokenKind::Semicolon, $cursor->current()->kind);
        self::assertSame('1', $cursor->previous()->lexeme);
        self::assertSame(TokenKind::Eof, $cursor->peek(-3)->kind);
        self::assertLessThanOrEqual(2, $cursor->bufferedCount());
    }

    #[Test]
    public function forwardOnlyCursorRejectsOutOfOrderRestore(): void
    {
        $cursor = new TokenCursor(generator: (new PhpLexer())->tokens('<?php echo 1;'), retainHistory: false);
        $outer = $cursor->mark();
        $cursor->consume();
        $inner = $cursor->mark();

        try {
            $cursor->restore($outer);
            self::fail('Expected invalid mark rejection');
        } catch (\LogicException) {
            self::assertSame($inner, $cursor->position());
        }

        $cursor->restore($inner);
        $cursor->restore($outer);
        self::assertSame(TokenKind::OpenTag, $cursor->current()->kind);
    }

    #[Test]
    public function forwardOnlyCursorRejectsCommitWithoutMark(): void
    {
        $cursor = new TokenCursor(generator: (new PhpLexer())->tokens('<?php echo 1;'), retainHistory: false);
        $this->expectException(\LogicException::class);
        $cursor->commit();
    }

    #[Test]
    public function defaultCursorRetainsUnboundedLookbehindForCompatibility(): void
    {
        $cursor = (new PhpLexer())->stream('<?php echo 1;');
        $cursor->consume();
        $cursor->consume();
        $cursor->consume();
        self::assertSame(TokenKind::OpenTag, $cursor->peek(-3)->kind);
    }

    #[Test]
    public function expectReportsAMismatchAndLeavesTheTokenInPlace(): void
    {
        $bag    = new DiagnosticBag();
        $cursor = (new PhpLexer())->stream('<?php ;', $bag);
        $cursor->consume();

        $found = $cursor->expect(TokenKind::Variable);

        self::assertSame(TokenKind::Semicolon, $found->kind);
        self::assertSame(TokenKind::Semicolon, $cursor->current()->kind);
        self::assertSame($bag, $cursor->bag());
        self::assertSame(DiagnosticCode::UNEXPECTED_TOKEN, $bag->errors()[0]->code);
        self::assertSame("Expected 'Variable', got 'Semicolon'", $bag->errors()[0]->message);
        self::assertSame(TokenKind::Semicolon, $cursor->expect(TokenKind::Semicolon)->kind);
        self::assertTrue($cursor->isAtEnd());
    }

    #[Test]
    public function marksRestoreOrCommitAPosition(): void
    {
        $cursor = TokenCursor::fromTokens([self::token(TokenKind::Variable, '$a'), self::token(TokenKind::Semicolon, ';')]);

        $mark = $cursor->mark();
        $cursor->consume();
        $cursor->consume();
        self::assertTrue($cursor->isAtEnd());

        $cursor->restore($mark);
        self::assertSame(0, $cursor->position());
        self::assertSame('$a', $cursor->current()->lexeme);

        $cursor->mark();
        $cursor->consume();
        $cursor->commit();
        self::assertSame(';', $cursor->current()->lexeme);
        self::assertNull($cursor->bag());
    }

    #[Test]
    public function recoveryReportsWhatItExpectedAndKeepsAnErrorNode(): void
    {
        $bag      = new DiagnosticBag();
        $cursor   = TokenCursor::fromTokens([self::token(TokenKind::Comma, ','), self::token(TokenKind::Semicolon, ';')], $bag);
        $recovery = new ErrorRecovery(budget: 0);

        $node = $recovery->recover(cursor: $cursor, bag: $bag, code: DiagnosticCode::UNEXPECTED_TOKEN, expected: [TokenKind::Variable, TokenKind::LeftParen]);

        self::assertSame(NodeKind::Error, $node->kind());
        self::assertSame([], $node->children());
        self::assertSame('Unrecoverable', $node->message());
        self::assertSame(DiagnosticCode::UNEXPECTED_TOKEN, $node->code());
        self::assertSame([TokenKind::Variable, TokenKind::LeftParen], $node->expected());
        self::assertSame("Expected Variable|LeftParen, got ','", $bag->errors()[0]->message);
        self::assertSame(0, $recovery->remainingBudget());
        self::assertTrue($cursor->isAtEnd(), 'panic mode skipped to the statement end and consumed it');
    }

    #[Test]
    public function mismatchWithoutDiagnosticBagDoesNotAdvance(): void
    {
        $token = self::token(TokenKind::Variable, '$a');
        $cursor = TokenCursor::fromTokens([$token]);
        self::assertSame($token, $cursor->expect(TokenKind::Semicolon));
        self::assertSame(0, $cursor->position());
        self::assertSame($token, $cursor->consume());
        self::assertTrue($cursor->isAtEnd());
    }

    #[Test]
    public function expectCascadeExpiresAfterExactlyTenConsumedTokens(): void
    {
        $bag = new DiagnosticBag();
        $cursor = TokenCursor::fromTokens(array_fill(0, 12, self::token(TokenKind::Variable, '$a')), $bag);
        $cursor->expect(TokenKind::Semicolon);

        for ($i = 0; $i < 9; ++$i) {
            $cursor->consume();
        }
        $span = $cursor->current()->span;
        $bag->error(DiagnosticCode::UNEXPECTED_TOKEN, \KaririCode\Parser\Enum\PassKind::Parse, 'suppressed', $span);
        self::assertSame(1, $bag->errorCount());
        self::assertSame(DiagnosticCode::CASCADE_SUPPRESSED, $bag->all()[1]->code);

        $cursor->consume();
        $bag->error(DiagnosticCode::UNEXPECTED_TOKEN, \KaririCode\Parser\Enum\PassKind::Parse, 'independent', $span);
        self::assertSame(2, $bag->errorCount());
        self::assertSame('independent', $bag->errors()[1]->message);
    }

    #[Test]
    public function nestedCommitKeepsOuterMarkAndLookaheadIdentity(): void
    {
        $cursor = new TokenCursor(generator: (new PhpLexer())->tokens('<?php $a = 1; $b = 2;'), retainHistory: false);
        $cursor->consume();
        $outer = $cursor->mark();
        $first = $cursor->current();
        $cursor->consume();
        $cursor->mark();
        $later = $cursor->peek(2);
        $cursor->consume();
        $cursor->commit();
        $cursor->restore($outer);

        self::assertSame($first, $cursor->current());
        self::assertSame($later, $cursor->peek(3));
        self::assertSame(1, $cursor->position());
        self::assertSame(TokenKind::OpenTag, $cursor->previous()->kind);
    }

    #[Test]
    public function theParseWithAttributeCarriesItsGrammarAndVersion(): void
    {
        $attribute = (new \ReflectionClass(self::class))->getAttributes(ParseWith::class)[0]->newInstance();

        self::assertSame(['php', '8.4'], [$attribute->grammar, $attribute->phpVersion]);
        self::assertSame(['php', '8.4'], [(new ParseWith())->grammar, (new ParseWith())->phpVersion]);
    }

    #[Test]
    public function indexedDefaultHistoryAndExhaustedSentinelContract(): void
    {
        $a = self::token(TokenKind::Variable, '$a');
        $b = self::token(TokenKind::Semicolon, ';');
        $cursor = TokenCursor::fromTokens([$a, $b]);
        $sentinel = $cursor->previous();
        self::assertSame(TokenKind::Eof, $sentinel->kind);
        self::assertSame('', $sentinel->lexeme);
        self::assertSame([0, 0, 0], [$sentinel->span->start->line, $sentinel->span->start->column, $sentinel->span->start->offset]);
        self::assertSame([0, 0, 0], [$sentinel->span->end->line, $sentinel->span->end->column, $sentinel->span->end->offset]);
        self::assertSame($sentinel, $cursor->peek(100));
        self::assertSame(2, $cursor->bufferedCount());
        self::assertSame($a, $cursor->consume());
        self::assertSame($b, $cursor->consume());
        self::assertSame($sentinel, $cursor->current());
        self::assertSame($a, $cursor->peek(-2));
        self::assertSame(2, $cursor->bufferedCount());
    }

    #[Test]
    public function indexedForwardCommitReleasesExactlyUnpinnedHistory(): void
    {
        $tokens = array_map(static fn(int $i): Token => self::token(TokenKind::Identifier, (string) $i), range(0, 5));
        $cursor = TokenCursor::fromTokens($tokens, retainHistory: false);
        $cursor->mark();
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame($tokens[$i], $cursor->consume());
        }
        self::assertSame(6, $cursor->bufferedCount());
        $cursor->commit();
        self::assertSame(3, $cursor->bufferedCount());
        self::assertSame($tokens[3], $cursor->previous());
        self::assertSame(TokenKind::Eof, $cursor->peek(-2)->kind);
        self::assertSame($tokens[4], $cursor->current());
    }

    #[Test]
    public function indexedBudgetCheckpointsRepeatAtExactReadInterval(): void
    {
        $checks = 0;
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$checks): bool {
            ++$checks;

            return false;
        }), $bag);
        $cursor = TokenCursor::fromTokens([self::token(TokenKind::Variable, '$a')], $bag, $budget);
        for ($i = 1; $i <= 3072; ++$i) {
            $cursor->peek();
            if ($i % 1024 === 1023 || $i % 1024 === 0 || $i % 1024 === 1) {
                self::assertSame(intdiv($i, 1024), $checks);
            }
        }
    }

    #[Test]
    public function spanMergeEqualOffsetsPreserveFirstEndpointIdentity(): void
    {
        $a = new Span(new Position(1, 2, 2), new Position(1, 4, 4));
        $b = new Span(new Position(1, 2, 2), new Position(1, 4, 4));
        $merged = Span::merge($a, $b);
        self::assertSame($a->start, $merged->start);
        self::assertSame($a->end, $merged->end);
        $reversed = Span::merge($b, $a);
        self::assertSame($b->start, $reversed->start);
        self::assertSame($b->end, $reversed->end);
    }

    #[Test]
    public function expectHandlePreservesColumnarMismatchCascadeAndEofSentinel(): void
    {
        $bag = new DiagnosticBag();
        $cursor = TokenCursor::fromColumns([[TokenKind::Variable, TokenKind::Eof], ['$a', ''], [0, 2], '$a'], $bag);

        $mark = $cursor->mark();
        self::assertSame(0, $cursor->expectHandle(TokenKind::Semicolon));
        self::assertSame(0, $cursor->position());
        self::assertSame(DiagnosticCode::UNEXPECTED_TOKEN, $bag->errors()[0]->code);
        self::assertSame(10, $bag->cascadeRemaining);
        $span = $cursor->current()->span;
        self::assertSame(0, $cursor->expectHandle(TokenKind::Variable));
        self::assertSame($span, $cursor->spanOf(0));
        self::assertSame(9, $bag->cascadeRemaining);

        $cursor->restore($mark);
        self::assertSame(0, $cursor->expectHandle(TokenKind::Variable));
        self::assertSame(1, $cursor->expectHandle(TokenKind::Eof));
        $sentinel = $cursor->current()->span;
        self::assertSame(3, $cursor->expectHandle(TokenKind::Eof));
        self::assertSame(3, $cursor->position());
        self::assertSame($sentinel, $cursor->spanOf(3));
    }

    #[Test]
    public function expectHandlePreservesListedBudgetedReadsAndIdentity(): void
    {
        $checks = 0;
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$checks): bool {
            ++$checks;

            return false;
        }), $bag);
        $token = self::token(TokenKind::Variable, '$a');
        $cursor = TokenCursor::fromTokens([$token], $bag, $budget);

        for ($i = 0; $i < 512; ++$i) {
            $mark = $cursor->mark();
            self::assertSame($token->span, $cursor->expectHandle(TokenKind::Variable));
            $cursor->restore($mark);
        }

        self::assertSame(1, $checks);
        self::assertSame(0, $cursor->position());
        self::assertSame(0, $bag->count());
    }

    #[Test]
    public function streamedExpressionParenthesizedOperandSpansPreserveClosingParen(): void
    {
        $parser = new \KaririCode\Parser\Core\Parser\PhpParser();
        $config = new \KaririCode\Parser\ValueObject\ParseConfig(limits: new ResourceLimits());

        $cases = [
            '<?php $x = &($a);' => [11, 16],
            '<?php ++($a);'     => [6, 12],
            '<?php $a && ($b);' => [6, 16],
            '<?php $a ?? ($b);' => [6, 16],
        ];

        foreach ($cases as $code => [$startOffset, $endOffset]) {
            $result = $parser->parse($code, $config);
            $stmt   = $result->ast?->children()[0];
            self::assertNotNull($stmt);
            $expr = $stmt->children()[0];
            $target = $expr instanceof \KaririCode\Parser\Core\AST\Expr\AssignNode ? $expr->value() : $expr;
            self::assertSame([$startOffset, $endOffset], [$target->span()->startOffset, $target->span()->endOffset], $code);
        }
    }

    private static function token(TokenKind $kind, string $lexeme): Token
    {
        return new Token(kind: $kind, lexeme: $lexeme, span: new Span(new Position(1, 0, 0), new Position(1, \strlen($lexeme), \strlen($lexeme))));
    }
}
