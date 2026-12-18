<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Tests\CaseBatches;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Each dereference after each kind of operand (dereference-cases.php),
 * parsed for every target on the indexed and the streamed route, against
 * Zend's verdict: `function () {}()`, `match (…) {…}()`, `1()`,
 * `__CLASS__()` or `$x++[0]` are syntax errors, `[1]::C` and `(1)::C`
 * compile errors, and the dereferences Zend's grammar takes parse.
 */
final class DereferenceConformanceTest extends TestCase
{
    /** @return array<string, array{string, bool, bool, bool}> source; whether Zend 8.4, 8.5 and 8.6 compile it */
    public static function cases(): array
    {
        /** @var array<string, array{string, bool, bool, bool}> */
        return require __DIR__ . '/../Fixture/dereference-cases.php';
    }

    /** @return array<string, array{array<string, array{string, bool, bool, bool}>}> sixteen cases a data set (CaseBatches) */
    public static function batches(): array
    {
        return CaseBatches::of(self::cases(), 16);
    }

    /** @param array<string, array{string, bool, bool, bool}> $cases */
    #[DataProvider('batches')]
    #[Test]
    public function eachTargetVersionDereferencesWhatZendCompiles(array $cases): void
    {
        $wrong = [];

        foreach ($cases as $id => [$body, $php84, $php85, $php86]) {
            $parser   = new PhpParser();
            $source   = '<?php ' . $body;
            $verdicts = [];

            foreach ([[PhpVersion::Php84, $php84], [PhpVersion::Php85, $php85], [PhpVersion::Php86, $php86]] as [$version, $expected]) {
                $errors = \array_map(static fn($d): string => $d->message, $parser->parse($source, new ParseConfig(targetVersion: $version, bind: false, typeCheck: false))->diagnostics->errors());

                $verdicts[$version->name] = [$expected, $errors === [] ? true : ($expected ? $errors : false)];
            }

            $streamed = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php86, limits: new ResourceLimits(), bind: false, typeCheck: false));

            $verdicts['streamed route'] = [$php86, !$streamed->hasErrors()];
            $wrong += CaseBatches::mismatches($id, $body, $verdicts);
        }

        self::assertSame([], $wrong);
    }

    #[Test]
    public function theInstalledZendCompilesWhatTheFixturesRecord(): void
    {
        if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80600) {
            self::markTestSkipped('Zend 8.4 and 8.5 lint here; tools/quality/php86-conformance.php lints Zend 8.6.');
        }

        $column = PHP_VERSION_ID >= 80500 ? 2 : 1;
        $dir    = \sys_get_temp_dir() . '/parser-dereference-' . \bin2hex(\random_bytes(6));
        self::assertTrue(\mkdir($dir));
        $paths = [];

        try {
            foreach (self::cases() as $id => $case) {
                $path   = $dir . '/' . \count($paths) . '.php';
                $source = '<?php ' . $case[0];
                self::assertSame(\strlen($source), \file_put_contents($path, $source));
                $paths[$path] = [$id, $case[$column]];
            }

            // One process lints every file; a compile error ends only its own file.
            $output = [];
            \exec(\escapeshellarg(PHP_BINARY) . ' -n -l ' . \implode(' ', \array_map(\escapeshellarg(...), \array_keys($paths))) . ' 2>&1', $output);
            $clean = \implode("\n", $output);

            foreach ($paths as $path => [$id, $expected]) {
                self::assertSame($expected, \str_contains($clean, 'No syntax errors detected in ' . $path), $id);
            }
        } finally {
            \array_map(\unlink(...), \array_keys($paths));
            \rmdir($dir);
        }
    }
}
