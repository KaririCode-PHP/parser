<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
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
    #[Test]
    public function characterIsCountedInTheNegotiatedEncoding(PositionEncoding $encoding, int $character): void
    {
        $source = "<?php\n\$ação = \"😀\" +;";
        $bag    = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->diagnostics;
        $lsp    = (new LspDiagnosticBridge())->toLsp($bag, $source, $encoding);

        self::assertNotSame([], $lsp);
        self::assertSame(['line' => 1, 'character' => $character], $lsp[0]['range']['start']);
        self::assertSame(9601, $lsp[0]['code']);
    }

    #[Test]
    public function everyFieldOfEachSeverityIsConverted(): void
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

    #[Test]
    public function charactersBeforeAPositionOnItsOwnLineAreCounted(): void
    {
        $source = "<?php\n\$é = '😀' . \$b;\n\$c";
        $bag    = new DiagnosticBag();
        $bag->error(code: 9601, pass: PassKind::Parse, message: 'm', span: new Span(new Position(line: 2, column: 15, offset: 21), new Position(line: 3, column: 2, offset: 27)));

        $character = static fn(PositionEncoding $encoding): array => (new LspDiagnosticBridge())->toLsp($bag, $source, $encoding)[0]['range'];

        self::assertSame(['start' => ['line' => 1, 'character' => 15], 'end' => ['line' => 2, 'character' => 2]], $character(PositionEncoding::Utf8));
        self::assertSame(['start' => ['line' => 1, 'character' => 12], 'end' => ['line' => 2, 'character' => 2]], $character(PositionEncoding::Utf16));
        self::assertSame(['start' => ['line' => 1, 'character' => 11], 'end' => ['line' => 2, 'character' => 2]], $character(PositionEncoding::Utf32));
    }

    #[Test]
    public function emptyBagReturnsNoDiagnosticsForEveryEncoding(): void
    {
        $bridge = new LspDiagnosticBridge();
        $bag    = new DiagnosticBag();

        foreach (PositionEncoding::cases() as $encoding) {
            self::assertSame([], $bridge->toLsp($bag, '', $encoding));
            self::assertSame([], $bridge->toLsp($bag, str_repeat("é😀\r\n", 10000), $encoding));
        }
    }

    #[Test]
    public function truncatedEmptyBagAndLaterResourceDiagnosticRemainObservable(): void
    {
        $bridge = new LspDiagnosticBridge();
        $bag    = new DiagnosticBag(max: 0, maxNonErrors: 0);
        $source = "é😀\n";
        $span   = new Span(new Position(line: 1, column: 0, offset: 0), new Position(line: 1, column: 6, offset: 6));
        $bag->error(code: 9601, pass: PassKind::Parse, message: 'discarded', span: $span);

        self::assertTrue($bag->isTruncated());
        self::assertSame(0, $bag->count());
        foreach (PositionEncoding::cases() as $encoding) {
            self::assertSame([], $bridge->toLsp($bag, $source, $encoding));
        }

        $bag->resourceLimit('terminal', $span);
        foreach (PositionEncoding::cases() as $encoding) {
            $out = $bridge->toLsp($bag, $source, $encoding);
            self::assertCount(1, $out);
            self::assertSame('terminal', $out[0]['message']);
            self::assertSame(1, $out[0]['severity']);
        }
    }
}
