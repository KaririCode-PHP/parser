<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TargetVersionCertificationTest extends TestCase
{
    #[Test]
    public function versionSwitchDoesNotLeakCompatibilityDiagnostics(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $old = new ParseConfig(targetVersion: PhpVersion::Php84);
        $new = new ParseConfig(targetVersion: PhpVersion::Php85);

        foreach (['<?php $x = 1 |> strlen(...);', '<?php (void) 1;'] as $source) {
            $accepted = $parser->parse($source, $new);
            self::assertFalse($accepted->hasErrors(), $source);
            $rejected = $parser->parse($source, $old);
            self::assertTrue($rejected->hasErrors(), $source);
            self::assertContains(DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE, array_map(
                static fn($diagnostic): int => $diagnostic->code,
                $rejected->diagnostics->errors(),
            ));
            self::assertFalse($parser->parse($source, $new)->hasErrors(), $source);
            self::assertFalse($accepted->hasErrors());
        }

        $shared = '<?php class A { public int $x { get => 1; } }';
        self::assertFalse($parser->parse($shared, $old)->hasErrors());
        self::assertFalse($parser->parse($shared, $new)->hasErrors());
    }
}
