<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\NativeTokenStream;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The cursor's kind-level, span and handle reads. A columnar cursor answers
 * them from its columns without building Token objects, builds each token's
 * Span once and no Position until one is read (ADR-020), and ticks the
 * cascade window once per consumed token. A
 * streamed cursor answers them from its tokens, and a budgeted one counts
 * every read of a buffered token toward its checkpoints.
 */
final class TokenCursorReadContractTest extends TestCase
{
    /** Tokens: <?php $a = f ( $b , 1 ) ; echo $a ; Eof (indices 0 to 13). */
    private const string SOURCE = '<?php $a = f($b, 1); echo $a;';

    #[Test]
    public function columnarReadsBuildNoTokenObjects(): void
    {
        $cursor = self::columnar(self::SOURCE);

        self::assertTrue($cursor->check(TokenKind::OpenTag));
        self::assertFalse($cursor->isAtEnd());
        self::assertSame(TokenKind::OpenTag, $cursor->kind());
        self::assertSame(TokenKind::Variable, $cursor->peekKind(1));
        self::assertSame('$a', $cursor->peekLexeme(1));
        self::assertSame('<?php', $cursor->lexeme());
        self::assertSame('<?php', $cursor->rereadLexeme());
        self::assertSame($cursor->currentSpan(), $cursor->rereadSpan());
        self::assertSame(0, $cursor->currentHandle());

        $cursor->advance();
        self::assertSame(TokenKind::OpenTag, $cursor->previousKind());
        self::assertSame('<?php', $cursor->previousLexeme());
        self::assertSame($cursor->spanOf(0), $cursor->previousSpan());
        self::assertSame(0, $cursor->previousHandle());
        self::assertTrue($cursor->step());
        self::assertTrue($cursor->accept(TokenKind::Assign));
        self::assertFalse($cursor->accept(TokenKind::Assign));
        $cursor->expectKind(TokenKind::Identifier);
        self::assertSame($cursor->spanOf(4), $cursor->expectSpan(TokenKind::LeftParen));
        self::assertSame(5, $cursor->consumeHandle());
        self::assertSame(6, $cursor->expectHandle(TokenKind::Comma));
        self::assertSame('1', $cursor->consumeLexeme());
        self::assertSame($cursor->spanOf(8), $cursor->consumeSpan());
        $cursor->join(0, 8);
        $cursor->join($cursor->spanOf(1), 12);
        $cursor->join(2, $cursor->spanOf(3));

        self::assertSame(9, $cursor->position());
        self::assertSame(0, $cursor->bufferedCount(), 'no Token object was built');
    }

    #[Test]
    public function columnarSpansAreBuiltOncePerToken(): void
    {
        $cursor = self::columnar(self::SOURCE);

        $open = $cursor->currentSpan();
        self::assertSame($open, $cursor->currentSpan());
        self::assertSame($open, $cursor->rereadSpan());
        self::assertSame($open, $cursor->spanOf(0));
        self::assertSame($open, $cursor->current()->span, 'a token built later reuses the span');

        $cursor->advance();
        self::assertSame($open, $cursor->previousSpan());
        self::assertSame($open, $cursor->previousSpan());

        $variable = $cursor->currentSpan();
        self::assertSame($variable, $cursor->consumeSpan());
        self::assertSame($variable, $cursor->previousSpan());

        $assign = $cursor->peek();
        self::assertSame($assign->span, $cursor->currentSpan(), 'a span read later is the token\'s span');
        self::assertSame($assign->span, $cursor->spanOf($cursor->consumeHandle()));
    }

    #[Test]
    public function joinCoversItsOperandsByTheirOffsets(): void
    {
        $cursor = self::columnar(self::SOURCE);

        // Two tokens: the join starts where the first starts and ends where
        // the second ends, positions read from the source when asked.
        $joined = $cursor->join(1, 3);
        self::assertSame([$cursor->spanOf(1)->startOffset, $cursor->spanOf(3)->endOffset], [$joined->startOffset, $joined->endOffset]);
        self::assertTrue($joined->equals(Span::merge($cursor->spanOf(1), $cursor->spanOf(3))));
        self::assertTrue($cursor->join(5, 7)->equals(Span::merge($cursor->spanOf(5), $cursor->spanOf(7))));

        // A node covering the token is the join itself, from either side.
        $node = $cursor->join(5, 9);
        self::assertSame($node, $cursor->join($node, 7));
        self::assertSame($node, $cursor->join(7, $node));
        self::assertTrue($cursor->join($cursor->spanOf(9), 5)->equals(Span::merge($cursor->spanOf(9), $cursor->spanOf(5))), 'a node after the token');
        self::assertTrue($cursor->join(7, $cursor->spanOf(5))->equals(Span::merge($cursor->spanOf(7), $cursor->spanOf(5))), 'a node before the token');

        // Past the end: the sentinel merges by its positions, as Span::merge() does.
        self::assertTrue($cursor->join(0, 99)->equals($cursor->spanOf(0)), 'past the end');
    }

    #[Test]
    public function joinWithATieCoversBothOperands(): void
    {
        $cursor = self::columnar(self::SOURCE);
        $token  = $cursor->spanOf(3);

        // A node ending where the token ends, and one starting where it starts.
        $endsTogether   = new Span(new Position(line: 1, column: 6, offset: 6), new Position(line: 1, column: 12, offset: 12));
        $startsTogether = new Span(new Position(line: 1, column: 11, offset: 11), new Position(line: 1, column: 19, offset: 19));

        self::assertEquals($endsTogether->end, $cursor->join($endsTogether, 3)->end);
        self::assertEquals($token->start, $cursor->join(3, $startsTogether)->start);
        self::assertTrue(Span::merge($endsTogether, $token)->equals($cursor->join($endsTogether, 3)));
        self::assertTrue(Span::merge($token, $startsTogether)->equals($cursor->join(3, $startsTogether)));
    }

    #[Test]
    public function joinWithTheEofTokenFollowsSpanMerge(): void
    {
        // The last token ends at the end of the source: the tie keeps its end.
        $flush = self::columnar('<?php echo 1;');
        self::assertEquals($flush->spanOf(3)->end, $flush->join(3, 4)->end);

        // Trailing whitespace: the Eof token's end.
        $trailing = self::columnar("<?php echo 1;\n");
        $eof      = $trailing->spanOf(4);
        self::assertEquals($eof->end, $trailing->join(3, 4)->end);
        self::assertSame(2, $eof->end->line);

        // The only token of an empty source is Eof: still in the stream.
        $empty  = self::columnar('');
        $joined = $empty->join(0, 5);
        self::assertSame(1, $joined->end->line);
        self::assertTrue(Span::merge($empty->spanOf(0), new Span(new Position(line: 0, column: 0, offset: 0), new Position(line: 0, column: 0, offset: 0)))->equals($joined));
    }

    /** @return iterable<string, array{\Closure(TokenCursor): void, int}> the read; Token objects it builds */
    public static function consumingReads(): iterable
    {
        yield 'consume' => [static function (TokenCursor $cursor): void {
            $cursor->consume();
        }, 1];
        yield 'advance' => [static function (TokenCursor $cursor): void {
            $cursor->advance();
        }, 0];
        yield 'step' => [static function (TokenCursor $cursor): void {
            $cursor->step();
        }, 0];
        yield 'consumeSpan' => [static function (TokenCursor $cursor): void {
            $cursor->consumeSpan();
        }, 0];
        yield 'consumeLexeme' => [static function (TokenCursor $cursor): void {
            $cursor->consumeLexeme();
        }, 0];
        yield 'consumeHandle' => [static function (TokenCursor $cursor): void {
            $cursor->consumeHandle();
        }, 0];
        yield 'accept' => [static function (TokenCursor $cursor): void {
            $cursor->accept(TokenKind::OpenTag);
        }, 0];
        yield 'expectKind' => [static function (TokenCursor $cursor): void {
            $cursor->expectKind(TokenKind::OpenTag);
        }, 0];
        yield 'expectSpan' => [static function (TokenCursor $cursor): void {
            $cursor->expectSpan(TokenKind::OpenTag);
        }, 0];
        yield 'expectHandle' => [static function (TokenCursor $cursor): void {
            $cursor->expectHandle(TokenKind::OpenTag);
        }, 0];
    }

    /** @param \Closure(TokenCursor): void $read */
    #[DataProvider('consumingReads')]
    #[Test]
    public function columnarConsumingReadsTickTheCascadeWindowOnce(\Closure $read, int $built): void
    {
        $bag    = new DiagnosticBag();
        $cursor = self::columnar(self::SOURCE, $bag);
        $bag->suppressCascade(3, DiagnosticCode::UNEXPECTED_TOKEN);

        $read($cursor);

        self::assertSame(1, $cursor->position());
        self::assertSame(2, $bag->cascadeRemaining);
        self::assertSame($built, $cursor->bufferedCount());
        self::assertSame(0, $bag->errorCount());

        $plain = self::columnar(self::SOURCE);
        $read($plain);
        self::assertSame(1, $plain->position(), 'a cursor without a bag consumes the same way');
    }

    #[Test]
    public function columnarExpectSpanReportsAMismatchAndStays(): void
    {
        $bag    = new DiagnosticBag();
        $cursor = self::columnar(self::SOURCE, $bag);

        $span = $cursor->expectSpan(TokenKind::Semicolon);

        self::assertSame(0, $cursor->position());
        self::assertSame(1, $bag->errorCount());
        self::assertEquals($cursor->spanOf(0), $span);
    }

    #[Test]
    public function streamedReadsAnswerFromTheTokens(): void
    {
        $cursor = (new PhpLexer())->stream(self::SOURCE);
        $cursor->advance();

        while (!$cursor->isAtEnd()) {
            $token    = $cursor->current();
            $next     = $cursor->peek(1);
            $previous = $cursor->previous();

            self::assertSame($token->kind, $cursor->kind());
            self::assertSame($token->lexeme, $cursor->lexeme());
            self::assertSame($token->lexeme, $cursor->rereadLexeme());
            self::assertSame($token->span, $cursor->currentSpan());
            self::assertSame($token->span, $cursor->rereadSpan());
            self::assertSame($token->span, $cursor->currentHandle());
            self::assertSame($next->kind, $cursor->peekKind(1));
            self::assertSame($next->lexeme, $cursor->peekLexeme(1));
            self::assertSame($previous->kind, $cursor->previousKind());
            self::assertSame($previous->lexeme, $cursor->previousLexeme());
            self::assertSame($previous->span, $cursor->previousSpan());
            self::assertSame($previous->span, $cursor->previousHandle());
            self::assertSame($token->span, $cursor->expectSpan($token->kind));
            self::assertSame($token, $cursor->previous());
        }
    }

    /** @return iterable<string, array{\Closure(TokenCursor): void, int}> the read; reads it counts */
    public static function budgetedReads(): iterable
    {
        yield 'consume' => [static function (TokenCursor $cursor): void {
            $cursor->consume();
        }, 1];
        yield 'expect' => [static function (TokenCursor $cursor): void {
            $cursor->expect(TokenKind::Variable);
        }, 2];
        yield 'check' => [static function (TokenCursor $cursor): void {
            $cursor->check(TokenKind::Variable);
        }, 1];
        yield 'match' => [static function (TokenCursor $cursor): void {
            $cursor->match(TokenKind::Semicolon);
        }, 1];
        yield 'isAtEnd' => [static function (TokenCursor $cursor): void {
            $cursor->isAtEnd();
        }, 1];
        yield 'current' => [static function (TokenCursor $cursor): void {
            $cursor->current();
        }, 1];
    }

    /** @param \Closure(TokenCursor): void $read */
    #[DataProvider('budgetedReads')]
    #[Test]
    public function budgetedReadsOfBufferedTokensReachTheCheckpoint(\Closure $read, int $reads): void
    {
        $checks = 0;
        $bag    = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$checks): bool {
            ++$checks;

            return false;
        }), $bag);
        $token  = new Token(kind: TokenKind::Variable, lexeme: '$a', span: new Span(new Position(line: 1, column: 0, offset: 0), new Position(line: 1, column: 2, offset: 2)));
        $cursor = TokenCursor::fromTokens(tokens: \array_fill(0, 2048, $token), bag: $bag, budget: $budget);
        for ($i = 1; $i <= \intdiv(1024, $reads); ++$i) {
            $read($cursor);
            self::assertSame(\intdiv($i * $reads, 1024), $checks, 'after ' . $i * $reads . ' reads');
        }
    }

    #[Test]
    public function restoreKeepsRetainedHistory(): void
    {
        $cursor = (new PhpLexer())->stream(self::SOURCE);

        for ($i = 0; $i < 5; ++$i) {
            $cursor->consume();
        }

        $mark = $cursor->mark();
        $cursor->consume();
        $buffered = $cursor->bufferedCount();
        $cursor->restore($mark);
        self::assertSame($buffered, $cursor->bufferedCount());

        $cursor->mark();
        $cursor->consume();
        $cursor->commit();
        self::assertSame($buffered, $cursor->bufferedCount());
        self::assertSame('<?php', $cursor->peek(-6)->lexeme);
    }

    private static function columnar(string $source, ?DiagnosticBag $bag = null): TokenCursor
    {
        $columns = (new NativeTokenStream())->columns($source);
        self::assertNotNull($columns);

        return TokenCursor::fromColumns($columns, $bag);
    }
}
