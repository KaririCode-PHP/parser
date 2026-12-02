<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// LSP 3.17: lines are 0-based, characters count code units of the
// negotiated encoding (UTF-16 by default). "😀" is 4 UTF-8 bytes,
// 2 UTF-16 units and 1 UTF-32 unit; "ç"/"ã" are 2 bytes, 1 unit.

final class LspDiagnosticBridgeTest extends TestCase
{
    /** @return array<string, array{PositionEncoding, int}> */
    public static function encodings(): array
    {
        return [
            'utf-8'  => [PositionEncoding::Utf8, 18],
            'utf-16' => [PositionEncoding::Utf16, 14],
            'utf-32' => [PositionEncoding::Utf32, 13],
        ];
    }

    #[DataProvider('encodings')]
    public function testCharacterIsCountedInTheNegotiatedEncoding(PositionEncoding $encoding, int $character): void
    {
        $source = "<?php\n\$ação = \"😀\" +;";
        $bag    = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->diagnostics;
        $lsp    = (new LspDiagnosticBridge())->toLsp($bag, $source, $encoding);

        self::assertNotSame([], $lsp);
        self::assertSame(['line' => 1, 'character' => $character], $lsp[0]['range']['start']);
        self::assertSame(9601, $lsp[0]['code']);
    }

    public function testEveryFieldOfEachSeverityIsConverted(): void
    {
        $source = "<?php\n// é\n\$x = 1;";
        $bag    = new DiagnosticBag();
        $span   = new Span(new Position(line: 3, column: 0, offset: 12), new Position(line: 3, column: 2, offset: 14));
        $bag->error(code: 9601, pass: PassKind::Parse, message: 'error', span: $span);
        $bag->warning(code: 9813, pass: PassKind::TypeCheck, message: 'warning', span: $span);
        $bag->info(code: 9603, pass: PassKind::Parse, message: 'info', span: $span);
        $bag->hint(code: 9600, pass: PassKind::Parse, message: 'hint', span: $span);

        $lsp = (new LspDiagnosticBridge())->toLsp($bag, $source);

        self::assertSame([1, 2, 3, 4], array_column($lsp, 'severity'));
        self::assertSame(['error', 'warning', 'info', 'hint'], array_column($lsp, 'message'));
        self::assertSame([9601, 9813, 9603, 9600], array_column($lsp, 'code'));
        self::assertSame(['kariricode-parser'], array_values(array_unique(array_column($lsp, 'source'))));
        self::assertSame(['start' => ['line' => 2, 'character' => 0], 'end' => ['line' => 2, 'character' => 2]], $lsp[0]['range']);
    }

    public function testCharactersBeforeAPositionOnItsOwnLineAreCounted(): void
    {
        $source = "<?php\n\$é = '😀' . \$b;\n\$c";
        $bag    = new DiagnosticBag();
        $bag->error(code: 9601, pass: PassKind::Parse, message: 'm', span: new Span(new Position(line: 2, column: 15, offset: 21), new Position(line: 3, column: 2, offset: 27)));

        $character = static fn(PositionEncoding $encoding): array => (new LspDiagnosticBridge())->toLsp($bag, $source, $encoding)[0]['range'];

        self::assertSame(['start' => ['line' => 1, 'character' => 15], 'end' => ['line' => 2, 'character' => 2]], $character(PositionEncoding::Utf8));
        self::assertSame(['start' => ['line' => 1, 'character' => 12], 'end' => ['line' => 2, 'character' => 2]], $character(PositionEncoding::Utf16));
        self::assertSame(['start' => ['line' => 1, 'character' => 11], 'end' => ['line' => 2, 'character' => 2]], $character(PositionEncoding::Utf32));
    }

    /** @return array<string, array{int, PositionEncoding, int, int}> */
    public static function denseEncodings(): array
    {
        $cases = [];
        foreach ([15, 16, 17, 1024, 1025] as $count) {
            $cases[$count . '-utf8']  = [$count, PositionEncoding::Utf8, 2, 6];
            $cases[$count . '-utf16'] = [$count, PositionEncoding::Utf16, 1, 3];
            $cases[$count . '-utf32'] = [$count, PositionEncoding::Utf32, 1, 2];
        }

        return $cases;
    }

    #[DataProvider('denseEncodings')]
    public function testDenseEndpointsKeepDiagnosticOrderAndEncoding(int $count, PositionEncoding $encoding, int $start, int $end): void
    {
        $source = "é😀\r\né😀\r\n";
        $bag    = new DiagnosticBag(max: 2048, maxNonErrors: 2048);
        for ($i = 0; $i < $count; ++$i) {
            $line = 2 - $i % 2;
            $base = ($line - 1) * 8;
            $span = new Span(new Position($line, 2, $base + 2), new Position($line, 6, $base + 6));
            $bag->warning(9501, PassKind::Parse, 'warning-' . $i, $span);
        }

        $out = (new LspDiagnosticBridge())->toLsp($bag, $source, $encoding);
        self::assertCount($count, $out);
        foreach ($out as $i => $row) {
            $line = 1 - $i % 2;
            self::assertSame(['start' => ['line' => $line, 'character' => $start], 'end' => ['line' => $line, 'character' => $end]], $row['range']);
            self::assertSame('warning-' . $i, $row['message']);
            self::assertSame(2, $row['severity']);
        }
    }

    public function testInconsistentDenseCoordinatesUseLegacySemantics(): void
    {
        $bag = new DiagnosticBag();
        $p   = new Position(2, 0, 0);
        for ($i = 0; $i < 16; ++$i) {
            $bag->error(9501, PassKind::Parse, 'inconsistent', new Span($p, $p));
        }

        $out = (new LspDiagnosticBridge())->toLsp($bag, "é\nabc");
        self::assertCount(16, $out);
        self::assertSame(['line' => 1, 'character' => 0], $out[15]['range']['start']);
    }

    public function testEmptyAndClampedUtf8Coordinates(): void
    {
        $bridge = new LspDiagnosticBridge();
        $bag    = new DiagnosticBag();
        self::assertSame([], $bridge->toLsp($bag, str_repeat("\n", 100000)));
        $p = new Position(2, 0, PHP_INT_MAX);
        $bag->error(9501, PassKind::Parse, 'clamped', new Span($p, $p));
        $out = $bridge->toLsp($bag, "é\nabc", PositionEncoding::Utf8);
        self::assertSame(['line' => 1, 'character' => 3], $out[0]['range']['start']);
    }

    public function testDenseUnicodeCountingAcrossChunkBoundary(): void
    {
        $source = str_repeat('é', 4095) . '😀x';
        $bag    = new DiagnosticBag();
        for ($i = 0; $i < 16; ++$i) {
            $p = new Position(1, 0, 8195);
            $bag->error(9501, PassKind::Parse, 'chunk', new Span($p, $p));
        }

        $bridge = new LspDiagnosticBridge();
        self::assertSame(4098, $bridge->toLsp($bag, $source, PositionEncoding::Utf16)[0]['range']['start']['character']);
        self::assertSame(4097, $bridge->toLsp($bag, $source, PositionEncoding::Utf32)[0]['range']['start']['character']);
    }
}
