<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Php86OverrideAndPfaTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function overrideCases(): array
    {
        return [
            'missing class' => ['class C { #[\Override] const X = 1; }', false],
            'missing enum' => ['enum E { #[\Override] case A; }', false],
            'missing interface' => ['interface I { #[\Override] const X = 1; }', false],
            'protected parent' => ['class P { protected const X = 1; } class C extends P { #[\Override] public const X = 2; }', true],
            'private parent' => ['class P { private const X = 1; } class C extends P { #[\Override] public const X = 2; }', false],
            'transitive interface' => ['interface I { const X = 1; } interface J extends I {} class C implements J { #[\Override] const X = 2; }', true],
            'closed missing parent' => ['class P {} class C extends P { #[\Override] const X = 2; }', false],
            'enum interface' => ['interface I { const A = 1; } enum E implements I { #[\Override] case A; }', true],
            'unknown external' => ['class C extends External { #[\Override] const X = 2; }', true],
            'namespace local attribute' => ['namespace App; class C { #[Override] const X = 1; }', true],
            'imported attribute' => ['namespace App; use \Override as O; class C { #[O] const X = 1; }', false],
            'case sensitive constants' => ['class P { const x = 1; } class C extends P { #[\Override] const X = 2; }', false],
            'trait deferred' => ['trait T { #[\Override] const X = 1; }', true],
        ];
    }

    #[DataProvider('overrideCases')]
    public function testOverrideContracts(string $body, bool $accepted): void
    {
        $result = self::parser()->parse('<?php ' . $body, new ParseConfig(targetVersion: PhpVersion::Php86));
        self::assertSame($accepted, !$result->hasErrors(), $body);
    }

    /** @return array<string, array{string, bool}> */
    public static function lintCases(): array
    {
        return [
            'positional partial' => ['f(1, ?);', true],
            'named partial' => ['f(b: ?, a: 1);', true],
            'remaining partial' => ['f(1, ...);', true],
            'constant partial' => ['const F = str_replace(" ", "", ?);', true],
            'variable constant argument' => ['const F = f($x, ?);', false],
            'constructor' => ['new C(1, ?);', false],
            'unpacking' => ['f(?, ...$args);', false],
            'nonfinal rest' => ['f(..., ?);', false],
            'positional after named' => ['f(a: 1, ?);', false],
            'direct nullsafe' => ['$obj?->f(1, ?);', false],
            'nullsafe receiver chain' => ['$obj?->child->f(?);', false],
            'nullsafe method chain' => ['$obj?->child()->f(?);', false],
            'separate nullsafe argument' => ['f($obj?->value, ?);', true],
            'missing constant override' => ['class C { #[\Override] const X = 1; }', false],
            'missing enum override' => ['enum E { #[\Override] case A; }', false],
            'legacy ternary' => ['$x = $a ? $b : $c;', true],
            'legacy callable' => ['$f = strlen(...);', true],
            'readonly default' => ['class C { public readonly int $x = 1; }', true],
        ];
    }

    #[DataProvider('lintCases')]
    public function testParserMatchesExpectedCompileTimeAcceptance(string $body, bool $accepted): void
    {
        $result = self::parser()->parse('<?php ' . $body, new ParseConfig(targetVersion: PhpVersion::Php86));
        self::assertSame($accepted, !$result->hasErrors(), $body);
    }

    #[DataProvider('lintCases')]
    public function testZend86Differential(string $body, bool $accepted): void
    {
        if (PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700) {
            self::markTestSkipped('Requires Zend PHP 8.6.');
        }

        $source = '<?php ' . $body;
        $path = tempnam(sys_get_temp_dir(), 'zend86-');
        self::assertNotFalse($path);
        try {
            self::assertSame(strlen($source), file_put_contents($path, $source));
            $output = [];
            $status = -1;
            exec(escapeshellarg(PHP_BINARY) . ' -n -l ' . escapeshellarg($path) . ' 2>&1', $output, $status);
            self::assertContains($status, [0, 255], implode("\n", $output));
            self::assertSame($accepted, $status === 0, $body . ': ' . implode("\n", $output));
            $result = self::parser()->parse($source, new ParseConfig(targetVersion: PhpVersion::Php86));
            self::assertSame($status === 0, !$result->hasErrors(), $body);
        } finally {
            unlink($path);
        }
    }

    private static function parser(): PhpParser
    {
        return new PhpParser(new NameBinder(), new PhpTypeChecker());
    }
}
