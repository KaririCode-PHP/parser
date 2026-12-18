<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class UnicodePositionContractsTest extends TestCase
{
    /** @return iterable<string, array{PositionEncoding, list<int>}> */
    public static function encodings(): iterable
    {
        yield 'utf8' => [PositionEncoding::Utf8, [0, 1, 3, 5, 8, 11, 15, 19]];
        yield 'utf16' => [PositionEncoding::Utf16, [0, 1, 2, 3, 4, 5, 7, 9]];
        yield 'utf32' => [PositionEncoding::Utf32, [0, 1, 2, 3, 4, 5, 6, 7]];
    }

    /** @param list<int> $expected */
    #[DataProvider('encodings')]
    #[Test]
    public function everyUtf8SequenceWidthAndBoundary(PositionEncoding $encoding, array $expected): void
    {
        $characters = ["\u{007F}", "\u{0080}", "\u{07FF}", "\u{0800}", "\u{FFFF}", "\u{10000}", "\u{10FFFF}"];
        $source = "first\r\n" . implode('', $characters) . "\r\n";
        $base = strlen("first\r\n");
        $bag = new DiagnosticBag();
        $offset = 0;
        foreach ($characters as $character) {
            $start = new Position(line: 2, column: $offset, offset: $base + $offset);
            $offset += strlen($character);
            $end = new Position(line: 2, column: $offset, offset: $base + $offset);
            $bag->error(code: 9601, pass: PassKind::Parse, message: 'boundary', span: new Span($start, $end));
        }

        $lsp = (new LspDiagnosticBridge())->toLsp($bag, $source, $encoding);
        self::assertCount(7, $lsp);
        foreach ($lsp as $index => $diagnostic) {
            self::assertSame([
                'start' => ['line' => 1, 'character' => $expected[$index]],
                'end' => ['line' => 1, 'character' => $expected[$index + 1]],
            ], $diagnostic['range']);
            self::assertSame(9601, $diagnostic['code']);
        }
    }

    #[Test]
    public function combiningMarksAndZwjCountCodeUnitsNotGraphemes(): void
    {
        $text = "e\u{0301}\u{1F469}\u{200D}\u{1F4BB}";
        $source = $text . "\r\n\r\nx";
        $end = new Position(line: 1, column: strlen($text), offset: strlen($text));
        $emptyLine = new Position(line: 2, column: 0, offset: strlen($text) + 2);
        $last = new Position(line: 3, column: 1, offset: strlen($source));
        $bag = new DiagnosticBag();
        $bag->warning(code: 9813, pass: PassKind::TypeCheck, message: 'first', span: new Span(Span::zero()->start, $end));
        $bag->info(code: 9603, pass: PassKind::Parse, message: 'second', span: new Span($emptyLine, $last));
        $bridge = new LspDiagnosticBridge();

        foreach ([[PositionEncoding::Utf8, 14], [PositionEncoding::Utf16, 7], [PositionEncoding::Utf32, 5]] as [$encoding, $count]) {
            $result = $bridge->toLsp($bag, $source, $encoding);
            self::assertSame(['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 0, 'character' => $count]], $result[0]['range']);
            self::assertSame(['start' => ['line' => 1, 'character' => 0], 'end' => ['line' => 2, 'character' => 1]], $result[1]['range']);
            self::assertSame([2, 3], array_column($result, 'severity'));
        }

        self::assertSame($bridge->toLsp($bag, $source, PositionEncoding::Utf16), $bridge->toLsp($bag, $source));
        self::assertSame([], $bridge->toLsp(new DiagnosticBag(), ''));
    }

    #[Test]
    public function eofAfterTrailingNewlineHasZeroCharacter(): void
    {
        $source = "é😀\n";
        $eof = new Position(line: 2, column: 0, offset: strlen($source));
        $bag = new DiagnosticBag();
        $bag->error(code: 9601, pass: PassKind::Parse, message: 'eof', span: new Span($eof, $eof));
        foreach (PositionEncoding::cases() as $encoding) {
            $result = (new LspDiagnosticBridge())->toLsp($bag, $source, $encoding);
            self::assertSame(['start' => ['line' => 1, 'character' => 0], 'end' => ['line' => 1, 'character' => 0]], $result[0]['range']);
        }
    }
}
