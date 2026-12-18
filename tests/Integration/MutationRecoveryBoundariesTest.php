<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationRecoveryBoundariesTest extends TestCase
{
    #[Test]
    public function defaultDiagnosticQuotasAreIndependentAndExact(): void
    {
        $bag = new DiagnosticBag();

        for ($i = 0; $i < 800; ++$i) {
            $bag->hint(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'hint', span: Span::zero());
        }

        self::assertSame(800, $bag->count());
        self::assertFalse($bag->isTruncated());
        $bag->hint(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'overflow', span: Span::zero());
        self::assertTrue($bag->isTruncated());
        self::assertSame(800, $bag->count());

        for ($i = 0; $i < 200; ++$i) {
            self::error($bag);
        }

        self::assertSame(200, $bag->errorCount());
        self::assertSame(1000, $bag->count());
        self::error($bag);
        self::assertSame(200, $bag->errorCount());
        self::assertCount(1000, $bag->forPass(PassKind::Parse));
        $bag->resourceLimit('terminal', Span::zero());
        self::assertSame(201, $bag->errorCount());
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $bag->errors()[200]->code);
    }

    #[Test]
    public function cascadeWindowExpiresAtExactConsumedTokenAndCanBeCleared(): void
    {
        $bag = new DiagnosticBag();
        $cursor = (new PhpLexer())->stream('<?php $a; $b;', $bag);
        $bag->suppressCascade(2, DiagnosticCode::UNEXPECTED_TOKEN);
        self::error($bag);
        $cursor->consume();
        self::error($bag);
        $cursor->consume();
        self::error($bag);
        self::assertSame(1, $bag->errorCount());
        self::assertSame(Severity::Info, $bag->all()[0]->severity);
        self::assertSame(Severity::Info, $bag->all()[1]->severity);
        self::assertSame(Severity::Error, $bag->all()[2]->severity);
        $bag->suppressCascade(10, DiagnosticCode::UNEXPECTED_TOKEN);
        $bag->clearCascade();
        self::error($bag);
        self::assertSame(2, $bag->errorCount());
    }

    #[Test]
    public function cursorMismatchDoesNotConsumeAndEofRemainsStable(): void
    {
        $bag = new DiagnosticBag();
        $cursor = (new PhpLexer())->stream('<?php $a;', $bag);
        $cursor->consume();
        $position = $cursor->position();
        $token = $cursor->expect(TokenKind::RightBrace);
        self::assertSame(TokenKind::Variable, $token->kind);
        self::assertSame($position, $cursor->position());
        self::assertSame(1, $bag->errorCount());
        self::assertSame(TokenKind::Variable, $cursor->consume()->kind);
        self::assertSame(TokenKind::Semicolon, $cursor->consume()->kind);
        self::assertSame(TokenKind::Eof, $cursor->peek()->kind);
        self::assertSame(TokenKind::Eof, $cursor->peek(10)->kind);
    }

    #[Test]
    public function documentedResourceDefaultsAndZeroSpan(): void
    {
        $limits = new ResourceLimits();
        self::assertSame(16777216, $limits->maxSourceBytes);
        self::assertSame(500000, $limits->maxTokens);
        self::assertSame(500000, $limits->maxNodes);
        self::assertSame(1024, $limits->maxTreeDepth);
        self::assertSame(1024, $limits->maxRecursionDepth);
        self::assertNull($limits->maxDurationMs);
        self::assertNull($limits->cancellationProbe);
        $span = Span::zero();
        self::assertSame([1, 0, 0], [$span->start->line, $span->start->column, $span->start->offset]);
        self::assertSame($span->start, $span->end);
    }

    private static function error(DiagnosticBag $bag): void
    {
        $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'unexpected', span: Span::zero());
    }
}
