<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// ── Compile-time linking (ADR-018) ───────────────────────────────────
//
// Each target version reports what Zend reports linking a source's
// classes while it compiles it: the first fatal error and the
// deprecations. The shared fixtures record Zend 8.4, 8.5 and 8.6; the
// installed Zend 8.4 or 8.5 lints the whole set again, Zend 8.6 runs
// tools/quality/inheritance-oracle.php check. Only fixed snippets are
// linted, never executed.

final class InheritanceTest extends TestCase
{
    /**
     * @return array<string, array{string, array{?string, list<string>}, array{?string, list<string>}, array{?string, list<string>}}>
     *         source; the first error and the sorted deprecations of Zend 8.4, 8.5 and 8.6
     */
    public static function cases(): array
    {
        /** @var array<string, array{string, array{?string, list<string>}, array{?string, list<string>}, array{?string, list<string>}}> */
        return require __DIR__ . '/../Fixtures/inheritance-cases.php';
    }

    /**
     * @param array{?string, list<string>} $php84
     * @param array{?string, list<string>} $php85
     * @param array{?string, list<string>} $php86
     */
    #[DataProvider('cases')]
    public function testEachTargetVersionReportsWhatZendReportsLinkingTheClasses(string $body, array $php84, array $php85, array $php86): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());

        foreach ([[PhpVersion::Php84, $php84], [PhpVersion::Php85, $php85], [PhpVersion::Php86, $php86]] as [$version, $expected]) {
            self::assertSame($expected, self::verdict($parser, $body, new ParseConfig(targetVersion: $version)), $version->name . ': ' . $body);
        }

        self::assertSame($php86, self::verdict($parser, $body, new ParseConfig(limits: new ResourceLimits(), targetVersion: PhpVersion::Php86)), 'budgeted route: ' . $body);
    }

    public function testWithoutTheTypeCheckerNothingIsLinked(): void
    {
        $result = (new PhpParser())->parse('<?php class A { final function f() {} } class B extends A { function f() {} }', new ParseConfig(bind: false, typeCheck: false));

        self::assertSame([], $result->diagnostics->errors());
    }

    public function testTheInstalledZendReportsWhatTheFixturesRecord(): void
    {
        if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80600) {
            self::markTestSkipped('Zend 8.4 and 8.5 lint here; tools/quality/inheritance-oracle.php check lints Zend 8.6.');
        }

        $column = PHP_VERSION_ID >= 80500 ? 2 : 1;
        $dir    = \sys_get_temp_dir() . '/parser-inheritance-' . \bin2hex(\random_bytes(6));
        self::assertTrue(\mkdir($dir));
        $paths = [];

        try {
            foreach (self::cases() as $id => $case) {
                $path   = $dir . '/' . \count($paths) . '.php';
                $source = '<?php ' . $case[0];
                self::assertSame(\strlen($source), \file_put_contents($path, $source));
                $paths[$path] = [$id, $case[$column]];
            }

            $output = [];
            \exec(\escapeshellarg(PHP_BINARY) . ' -n -d error_reporting=-1 -d display_errors=1 -l ' . \implode(' ', \array_map(\escapeshellarg(...), \array_keys($paths))) . ' 2>&1', $output);
            $verdicts = [];

            foreach ($output as $line) {
                if (\preg_match('/\A(Fatal error|Deprecated): (.*) in (\S+) on line \d+\z/', $line, $m) !== 1) {
                    continue;
                }

                if ($m[1] === 'Deprecated') {
                    $verdicts[$m[3]][1][] = (string) \preg_replace('/\A(?:\S+::)?\S*\(\): /', '', $m[2]);
                } else {
                    $verdicts[$m[3]][0] ??= $m[2];
                }
            }

            foreach ($paths as $path => [$id, $expected]) {
                $deprecations = $verdicts[$path][1] ?? [];
                \sort($deprecations);
                self::assertSame($expected, [$verdicts[$path][0] ?? null, $deprecations], $id);
            }
        } finally {
            foreach (\array_keys($paths) as $path) {
                \unlink($path);
            }

            \rmdir($dir);
        }
    }

    /** @return array{?string, list<string>} the first error and the sorted deprecations */
    private static function verdict(PhpParser $parser, string $body, ParseConfig $config): array
    {
        $result       = $parser->parse('<?php ' . $body, $config);
        $errors       = $result->diagnostics->errors();
        $deprecations = [];

        foreach ($result->diagnostics->all() as $diagnostic) {
            if ($diagnostic->code === DiagnosticCode::DEPRECATED_SYNTAX) {
                $deprecations[] = $diagnostic->message;
            }
        }

        \sort($deprecations);

        return [$errors === [] ? null : $errors[0]->message, $deprecations];
    }
}
