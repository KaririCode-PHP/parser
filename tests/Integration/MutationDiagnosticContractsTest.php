<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationDiagnosticContractsTest extends TestCase
{
    #[Test]
    public function defaultBudgetsReserveErrorsIndependentlyOfHints(): void
    {
        $bag = new DiagnosticBag();

        for ($i = 0; $i < 801; ++$i) {
            $bag->hint(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'hint', span: Span::zero());
        }

        self::assertCount(800, $bag->all());
        self::assertSame(0, $bag->errorCount());
        self::assertTrue($bag->isTruncated());

        for ($i = 0; $i < 201; ++$i) {
            self::error($bag);
        }

        self::assertCount(1000, $bag->all());
        self::assertCount(200, $bag->errors());
        $bag->resourceLimit('budget', Span::zero());
        self::assertCount(201, $bag->errors());
        self::assertCount(1001, $bag->forPass(PassKind::Parse));
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $bag->errors()[200]->code);
    }

    #[Test]
    public function cascadeWindowEndsExactlyAtTheNthConsumedToken(): void
    {
        $bag = new DiagnosticBag();
        self::error($bag);
        $bag->suppressCascade(2, DiagnosticCode::UNEXPECTED_TOKEN);
        self::error($bag);
        $bag->tickCascade();
        self::error($bag);
        $bag->tickCascade();
        self::error($bag);
        $bag->tickCascade();
        $bag->clearCascade();
        self::error($bag);
        self::assertCount(3, $bag->errors());
        self::assertSame([Severity::Error, Severity::Info, Severity::Info, Severity::Error, Severity::Error], array_map(static fn($d): Severity => $d->severity, $bag->all()));
        self::assertSame(DiagnosticCode::CASCADE_SUPPRESSED, $bag->all()[1]->code);
        self::assertSame(DiagnosticCode::CASCADE_SUPPRESSED, $bag->all()[2]->code);
    }

    #[Test]
    public function lspPositionsAcrossConsecutiveNewlinesAndUnicodeWidths(): void
    {
        $source = "\né😀\n\n中x";
        $bag = new DiagnosticBag();
        $span = new Span(new Position(line: 2, column: 6, offset: 7), new Position(line: 4, column: 3, offset: 12));
        $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'location', span: $span);
        $bridge = new LspDiagnosticBridge();
        $cases = [
            [PositionEncoding::Utf8, 6, 3],
            [PositionEncoding::Utf16, 3, 1],
            [PositionEncoding::Utf32, 2, 1],
        ];

        foreach ($cases as [$encoding, $start, $end]) {
            $result = $bridge->toLsp(bag: $bag, source: $source, encoding: $encoding);
            self::assertSame(['start' => ['line' => 1, 'character' => $start], 'end' => ['line' => 3, 'character' => $end]], $result[0]['range']);
            self::assertSame(1, $result[0]['severity']);
            self::assertSame('location', $result[0]['message']);
        }
    }

    private static function error(DiagnosticBag $bag): void
    {
        $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'error', span: Span::zero());
    }
}
