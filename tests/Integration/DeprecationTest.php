<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Tests\CaseBatches;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Compile-time deprecations (ADR-016) ──────────────────────────────
//
// Each target version warns of the deprecations Zend raises compiling a
// source for it: the shared fixtures record Zend 8.4, 8.5 and 8.6. The
// installed Zend 8.4 or 8.5 lints the whole set again; Zend 8.6 runs
// tools/quality/php86-deprecation-oracle.php. Only fixed snippets are
// linted, never executed.

final class DeprecationTest extends TestCase
{
    /** @return array<string, array{string, list<string>, list<string>, list<string>}> source; the deprecations of Zend 8.4, 8.5 and 8.6, sorted */
    public static function cases(): array
    {
        /** @var array<string, array{string, list<string>, list<string>, list<string>}> */
        return require __DIR__ . '/../Fixture/deprecation-cases.php';
    }

    /** @return array<string, array{array<string, array{string, list<string>, list<string>, list<string>}>}> sixteen cases a data set (CaseBatches) */
    public static function batches(): array
    {
        return CaseBatches::of(self::cases(), 16);
    }

    /** @param array<string, array{string, list<string>, list<string>, list<string>}> $cases */
    #[DataProvider('batches')]
    #[Test]
    public function eachTargetVersionWarnsOfTheDeprecationsZendRaises(array $cases): void
    {
        $wrong = [];

        foreach ($cases as $id => [$body, $php84, $php85, $php86]) {
            $parser   = new PhpParser();
            $verdicts = [];

            foreach ([[PhpVersion::Php84, $php84], [PhpVersion::Php85, $php85], [PhpVersion::Php86, $php86]] as [$version, $expected]) {
                $verdicts[$version->name] = [$expected, self::deprecations($parser, $body, new ParseConfig(targetVersion: $version, bind: false, typeCheck: false))];
            }

            $verdicts['streamed route'] = [$php86, self::deprecations($parser, $body, new ParseConfig(targetVersion: PhpVersion::Php86, limits: new ResourceLimits(), bind: false, typeCheck: false))];
            $wrong += CaseBatches::mismatches($id, $body, $verdicts);
        }

        self::assertSame([], $wrong);
    }

    #[Test]
    public function theInstalledZendRaisesWhatTheFixturesRecord(): void
    {
        if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80600) {
            self::markTestSkipped('Zend 8.4 and 8.5 lint here; tools/quality/php86-deprecation-oracle.php lints Zend 8.6.');
        }

        $column = PHP_VERSION_ID >= 80500 ? 2 : 1;
        $dir    = \sys_get_temp_dir() . '/parser-deprecations-' . \bin2hex(\random_bytes(6));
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
            $raised = [];

            foreach ($output as $line) {
                if (\preg_match('/\ADeprecated: (.*) in (\S+) on line \d+\z/', $line, $m) === 1) {
                    $raised[$m[2]][] = (string) \preg_replace(pattern: ['/\A(?:\S+::)?\S*\(\): /', '/class@anonymous\S*?\$\w+/'], replacement: ['', 'class@anonymous'], subject: $m[1]);
                }
            }

            foreach ($paths as $path => [$id, $expected]) {
                $found = $raised[$path] ?? [];
                \sort($found);
                self::assertSame($expected, $found, $id);
            }
        } finally {
            \array_map(\unlink(...), \array_keys($paths));
            \rmdir($dir);
        }
    }

    #[Test]
    public function aDeprecationIsAWarningWithItsSpan(): void
    {
        $result = (new PhpParser())->parse('<?php $x = (integer) 1;', new ParseConfig(bind: false, typeCheck: false));
        $all    = $result->diagnostics->all();

        self::assertFalse($result->hasErrors());
        self::assertCount(1, $all);
        self::assertSame(DiagnosticCode::DEPRECATED_SYNTAX, $all[0]->code);
        self::assertSame(Severity::Warning, $all[0]->severity);
        self::assertSame([11, 20], [$all[0]->span->start->offset, $all[0]->span->end->offset]);
    }

    #[Test]
    public function aVoidArrowFunctionThatReturnsByReferenceIsDeprecatedBeforeItFails(): void
    {
        // Zend raises the deprecation, then "A void function must not return
        // a value": an arrow function returns its body.
        foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $version) {
            $messages = [];

            foreach ((new PhpParser())->parse('<?php $f = fn&(): void => null;', new ParseConfig(targetVersion: $version, bind: false, typeCheck: false))->diagnostics->all() as $diagnostic) {
                if ($diagnostic->code === DiagnosticCode::DEPRECATED_SYNTAX) {
                    $messages[] = $diagnostic->message;
                }
            }

            self::assertSame(['Returning by reference from a void function is deprecated'], $messages, $version->name);
        }
    }

    #[Test]
    public function theDeprecationsRideOnTheTree(): void
    {
        $parser = new PhpParser();
        $tree   = $parser->parse('<?php $x = `ls`;', new ParseConfig(targetVersion: PhpVersion::Php84))->ast;
        self::assertNotNull($tree);

        /** @var list<array{PhpVersion, string, \KaririCode\Parser\ValueObject\Span}> $notes */
        $notes = $tree->attribute('deprecations');
        self::assertCount(1, $notes);
        self::assertSame(PhpVersion::Php85, $notes[0][0]);
        self::assertNull($parser->parse('<?php $x = 1;')->ast?->attribute('deprecations'), 'a parse starts with none');
    }

    /**
     * @return list<string> the deprecation warnings, sorted; an error, or a deprecation of
     *                      another severity, is listed with its severity, which no fixture expects
     */
    private static function deprecations(PhpParser $parser, string $body, ParseConfig $config): array
    {
        $result   = $parser->parse('<?php ' . $body, $config);
        $messages = \array_map(static fn($error): string => 'Error: ' . $error->message, $result->diagnostics->errors());

        foreach ($result->diagnostics->all() as $diagnostic) {
            if ($diagnostic->code === DiagnosticCode::DEPRECATED_SYNTAX) {
                $messages[] = $diagnostic->severity === Severity::Warning ? $diagnostic->message : $diagnostic->severity->name . ': ' . $diagnostic->message;
            }
        }

        \sort($messages);

        return $messages;
    }
}
