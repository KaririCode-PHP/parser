<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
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

        $this->assertNotSame([], $lsp);
        $this->assertSame(['line' => 1, 'character' => $character], $lsp[0]['range']['start']);
        $this->assertSame(9101, $lsp[0]['code']);
    }
}
