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
 * The installed Zend compiler is an independent acceptance oracle.
 * Only lint fixed snippets; never execute their contents.
 */
final class ZendPhpVersionTest extends TestCase
{
    /** @return array<string, array{string, bool, bool}> */
    public static function cases(): array
    {
        return [
            'pipe' => ['$x |> trim(...);', false, true],
            'pipe chain' => ['$x |> trim(...) |> strlen(...);', false, true],
            'void statement' => ['(void) f();', false, true],
            'void final for condition' => ['for (; (void) f(); ) {}', false, false],
            'void intermediate condition' => ['for (; (void) f(), true; ) {}', false, true],
            'void assignment' => ['$x = (void) f();', false, false],
            'void argument' => ['f((void) g());', false, false],
            'clone with' => ['clone($x, []);', false, true],
            'clone trailing comma' => ['clone($x,);', false, true],
            'legacy clone and callable' => ['clone($x); $f = strlen(...);', true, true],
            'final promotion' => ['class C { public function __construct(final int $x) {} }', false, true],
            'final private promotion' => ['class C { public function __construct(final private int $x) {} }', false, true],
            'final outside constructor' => ['function f(final int $x) {}', false, false],
            'constant closure' => ['const F = static function () {};', false, true],
            'constant callable' => ['const F = [strlen(...)];', false, true],
            'constant cast' => ['const X = (int) "42";', false, true],
            'nonstatic constant closure' => ['const F = function () {};', false, false],
            'constant arrow' => ['const F = static fn() => 1;', false, false],
            'dynamic constant callable' => ['const F = $name(...);', false, false],
            'constant ordinary call' => ['const F = strlen("x");', false, false],
            'property object cast' => ['class C { public object $x = (object) []; }', false, false],
            'nodiscard void' => ['#[\\NoDiscard] function f(): void {}', true, false],
            'nodiscard constructor' => ['class C { #[\\NoDiscard] function __construct() {} }', true, false],
            'nodiscard value' => ['#[\\NoDiscard] function f(): int { return 1; }', true, true],
            'dynamic static local' => ['function f() { static $x = getValue(); }', true, true],
            'pipe parenthesized arrow' => ['$x |> (fn($n) => $n + 1);', false, true],
            'void initializer and step' => ['for ((void) f(); true; (void) g()) {}', false, true],
            'void return' => ['function f() { return (void) g(); }', false, false],
            'void echo' => ['echo (void) f();', false, false],
            'final variadic promotion' => ['class C { function __construct(final int ...$x) {} }', false, false],
            'constant capturing closure' => ['const F = [static function () use ($x) {}];', false, false],
            'constant nested runtime body' => ['const F = static function ($x) { $g = fn($y) => $y; return $g($x); };', false, true],
            'constant cast variable' => ['const X = (int) $x;', false, false],
            'class constant object cast' => ['class C { const X = (object) []; }', false, false],
            'ordinary call in parameter default' => ['function f($x = strlen("x")) {}', false, false],
            'match and nullsafe' => ['$x = match ($obj?->id) { 1, 2 => true, default => false };', true, true],
            'named argument' => ['f(value: [1, 2]);', true, true],
            'dnf signature' => ['function f((A&B)|C $x): (A&B)|C { return $x; }', true, true],
            'typed class constant' => ['class C { public const int VALUE = 1; }', true, true],
            'asymmetric property visibility' => ['class C { public private(set) int $value = 1; }', true, true],
            'legacy empty for clauses' => ['for (;;) { break; }', true, true],
            'legacy typed closures' => ['$a = function (): int { return 1; }; $b = fn(): int => 2;', true, true],
        ];
    }

    #[DataProvider('cases')]
    #[Test]
    public function acceptanceMatchesZend(string $body, bool $php84, bool $php85): void
    {
        if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80600) {
            self::markTestSkipped('This corpus targets Zend 8.4 and 8.5.');
        }

        $modern = PHP_VERSION_ID >= 80500;
        $expected = $modern ? $php85 : $php84;
        $target = $modern ? PhpVersion::Php85 : PhpVersion::Php84;
        $source = '<?php ' . $body;
        $lint = self::lint($source);

        self::assertSame($expected, $lint, 'Unexpected Zend acceptance: ' . $body);
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source, new ParseConfig(targetVersion: $target));
        self::assertSame($lint, !$result->hasErrors(), 'Parser diverges from Zend: ' . $body);
    }

    #[DataProvider('cases')]
    #[Test]
    public function bothTargetVersionsAreIndependentOfHostAndParseOrder(string $body, bool $php84, bool $php85): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $source = '<?php ' . $body;

        foreach ([[PhpVersion::Php85, $php85], [PhpVersion::Php84, $php84], [PhpVersion::Php85, $php85]] as [$version, $expected]) {
            $result = $parser->parse($source, new ParseConfig(targetVersion: $version));
            self::assertSame($expected, !$result->hasErrors(), $version->name . ': ' . $body);
            if ($expected) {
                self::assertNotNull($result->ast);
            }
        }
    }

    private static function lint(string $source): bool
    {
        $path = tempnam(sys_get_temp_dir(), 'parser-zend-');
        self::assertNotFalse($path);

        try {
            self::assertSame(strlen($source), file_put_contents($path, $source));
            $output = [];
            $status = -1;
            exec(escapeshellarg(PHP_BINARY) . ' -n -l ' . escapeshellarg($path) . ' 2>&1', $output, $status);
            self::assertContains($status, [0, 255], implode("\n", $output));

            return $status === 0;
        } finally {
            unlink($path);
        }
    }
}
