<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\FragmentContext;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Core\Parser\Pratt\StringInterpolation;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\ResourceExhausted;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TerminationBudgetCertificationTest extends TestCase
{
    #[Group('fail-closed')]
    #[Test]
    public function fragmentCancelsBeforeFirstTokenAndClearsBudget(): void
    {
        $bag = new DiagnosticBag();
        $span = Span::zero();
        $budget = self::budget($bag, 2);
        $lexer = new PhpLexer();
        $seen = 0;
        $cancelled = false;
        try {
            foreach ($lexer->fragment(str_repeat(' ', 4096) . '$x', 0, $bag, new FragmentContext($budget, $span)) as $token) {
                ++$seen;
            }
        } catch (ResourceExhausted) {
            $cancelled = true;
        }
        self::assertTrue($cancelled);
        self::assertSame(0, $seen);
        self::assertCancellation($bag, $span);
        $tokens = iterator_to_array($lexer->fragment('$x', 0), false);
        self::assertSame(TokenKind::Variable, $tokens[0]->kind);
        self::assertSame(TokenKind::Eof, $tokens[1]->kind);
    }

    #[Group('fail-closed')]
    #[Test]
    public function interpolationUsesEnclosingSpanWhenFragmentCancels(): void
    {
        $bag = new DiagnosticBag();
        $lexeme = '"{$x' . str_repeat(' ', 4096) . '}"';
        $span = new Span(new Position(5, 10, 100), new Position(5, 10 + strlen($lexeme), 100 + strlen($lexeme)));
        $token = new Token(TokenKind::LiteralString, $lexeme, $span);
        $scanner = new StringInterpolation(new ExpressionParser());
        $cancelled = false;
        try {
            $scanner->parse($token, $bag, self::budget($bag, 2));
        } catch (ResourceExhausted) {
            $cancelled = true;
        }
        self::assertTrue($cancelled);
        self::assertCancellation($bag, $span);
    }

    #[Group('fail-closed')]
    #[Test]
    public function bufferedLookaheadObservesCancellationWithoutConsumption(): void
    {
        $bag = new DiagnosticBag();
        $span = Span::zero();
        $token = new Token(TokenKind::Eof, '', $span);
        $cursor = TokenCursor::fromTokens([$token], $bag, self::budget($bag, 1));
        for ($i = 0; $i < 1023; ++$i) {
            self::assertSame($token, $cursor->peek());
        }
        self::assertTrue($bag->isEmpty());
        $cancelled = false;
        try {
            $cursor->peek();
        } catch (ResourceExhausted) {
            $cancelled = true;
        }
        self::assertTrue($cancelled);
        self::assertSame(0, $cursor->position());
        self::assertCancellation($bag, $span);
    }

    private static function budget(DiagnosticBag $bag, int $limit): ResourceBudget
    {
        $checks = 0;
        return new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$checks, $limit): bool {
            return ++$checks >= $limit;
        }), $bag);
    }

    private static function assertCancellation(DiagnosticBag $bag, Span $span): void
    {
        self::assertCount(1, $bag->errors());
        $diagnostic = $bag->errors()[0];
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $diagnostic->code);
        self::assertSame('Resource limit exceeded: cancelled', $diagnostic->message);
        self::assertSame($span, $diagnostic->span);
    }
}
