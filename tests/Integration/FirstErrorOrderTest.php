<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Sources with two compile errors. Zend stops at the first one; the parser
 * reports both, the first one first: Zend compiles the top-level
 * statements in order (zend_compile_top_stmt()), checks a declare before
 * its body (zend_compile_declare()), and stops the parse at an `encoding`
 * that is not a literal (zend_handle_encoding_declaration()). The first
 * error is the same in Zend 8.4, 8.5 and 8.6; the installed Zend lints the
 * sources again. Only fixed snippets are linted, never executed.
 */
final class FirstErrorOrderTest extends TestCase
{
    /** @return array<string, array{string, string}> a source; Zend's first error */
    public static function sources(): array
    {
        return [
            'a declare before its body' => ['declare(ticks=$x) { function f(void $y) {} }', 'declare(ticks) value must be a literal'],
            'a declare after an error' => ['function f(void $x) {} declare(ticks=$x);', 'void cannot be used as a parameter type'],
            'a declare before an error' => ['declare(ticks=$x); function f(void $y) {}', 'declare(ticks) value must be a literal'],
            'an encoding Zend parses' => ['function f(void $x) {} declare(encoding=$x);', 'Encoding must be a literal'],
            'strict_types after an error' => ['function f(void $x) {} declare(strict_types=1);', 'void cannot be used as a parameter type'],
            'a namespace after an error' => ['function f(void $x) {} namespace N;', 'void cannot be used as a parameter type'],
            'a class name after an error' => ['function f(void $x) {} class C { function g() { return new \static; } }', 'void cannot be used as a parameter type'],
            'a class name before an error' => ['class C { function g() { return new \static; } } function f(void $x) {}', "'\\static' is an invalid class name"],
        ];
    }

    #[DataProvider('sources')]
    #[Test]
    public function theFirstErrorIsZends(string $source, string $first): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());

        foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $version) {
            $errors = $parser->parse('<?php ' . $source, new ParseConfig(targetVersion: $version))->diagnostics->errors();

            self::assertCount(2, $errors, $version->name);
            self::assertSame($first, $errors[0]->message, $version->name);
        }
    }

    #[Test]
    public function theInstalledZendStopsAtThatError(): void
    {
        $dir = \sys_get_temp_dir() . '/parser-first-error-' . \bin2hex(\random_bytes(6));
        self::assertTrue(\mkdir($dir));
        $paths = [];

        try {
            foreach (self::sources() as $id => [$source, $first]) {
                $path = $dir . '/' . \count($paths) . '.php';
                self::assertSame(\strlen('<?php ' . $source), \file_put_contents($path, '<?php ' . $source));
                $paths[$path] = [$id, $first];
            }

            $output = [];
            \exec(\escapeshellarg(PHP_BINARY) . ' -n -d error_reporting=-1 -d display_errors=1 -l ' . \implode(' ', \array_map(\escapeshellarg(...), \array_keys($paths))) . ' 2>&1', $output);
            $fatal = [];

            foreach ($output as $line) {
                if (\preg_match('/\AFatal error: (.*) in (\S+) on line \d+\z/', $line, $m) === 1) {
                    $fatal[$m[2]] ??= $m[1];
                }
            }

            foreach ($paths as $path => [$id, $first]) {
                self::assertSame($first, $fatal[$path] ?? null, $id);
            }
        } finally {
            foreach (\array_keys($paths) as $path) {
                \unlink($path);
            }

            \rmdir($dir);
        }
    }
}
