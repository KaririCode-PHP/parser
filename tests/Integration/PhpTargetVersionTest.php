<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PhpTargetVersionTest extends TestCase
{
    /** @return list<array{string}> */
    public static function newFeatures(): array
    {
        return [
            ['$x |> trim(...);'],
            ['(void) f();'],
            ['clone($x, []);'],
            ['class C { function __construct(final int $x) {} }'],
            ['#[A] const X = 1;'],
            ['const F = static function () {};'],
            ['const F = [strlen(...)];'],
            ['const X = (int) "42";'],
        ];
    }

    #[DataProvider('newFeatures')]
    #[Test]
    public function featureGateIsIndependentOfHostAndCache(string $body): void
    {
        $parser = new PhpParser();
        $source = '<?php ' . $body;
        $modern = new ParseConfig(optimize: true, targetVersion: PhpVersion::Php85);
        $legacy = new ParseConfig(optimize: true, targetVersion: PhpVersion::Php84);
        self::assertFalse($parser->parse($source, $modern)->hasErrors());
        $rejected = $parser->parse($source, $legacy);
        self::assertContains(DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE, array_map(static fn($d): int => $d->code, $rejected->diagnostics->errors()));
        self::assertFalse($parser->parse($source, $modern)->hasErrors());
        self::assertFalse($parser->parse($source, new ParseConfig(optimize: true, targetVersion: PhpVersion::Php86))->hasErrors());
    }

    #[Test]
    public function legacySyntaxAndRuntimeCallablesRemainAvailable(): void
    {
        $source = '<?php clone($x); $f = strlen(...); $g = static function () {}; $x = (int) "42";';
        $result = (new PhpParser())->parse($source, new ParseConfig(targetVersion: PhpVersion::Php84));
        self::assertFalse($result->hasErrors());
    }

    #[Test]
    public function noDiscardIsInertForLegacyTarget(): void
    {
        $source = '<?php #[\\NoDiscard] function f(): void {}';
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        self::assertFalse($parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php84))->hasErrors());
        self::assertTrue($parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php85))->hasErrors());
    }
}
