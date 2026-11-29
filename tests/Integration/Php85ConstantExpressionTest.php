<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Visitor\PrettyPrinter;
use PhpParser\NodeDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Php85ConstantExpressionTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function validCases(): array
    {
        return [
            'namespace constant' => ['const F = static function (int $x): int { return $x + 1; };'],
            'class constant' => ['class C { const F = static function () { return trim(" x "); }; }'],
            'property default' => ['class C { public \\Closure $f = static function ($x) { return $x; }; }'],
            'parameter default' => ['function f(\\Closure $callback = static function ($x) { return $x; }) {}'],
            'attribute argument' => ['#[A(static function ($x) { return $x; })] class C {}'],
            'array of closures' => ['const F = [static function ($x) { return $x; }, strlen(...)];'],
            'qualified callable' => ['const F = \\strlen(...);'],
            'static callable' => ['class C { const F = self::f(...); public static function f() {} }'],
            'scalar cast' => ['const X = (int) "42", Y = (string) 42;'],
            'array cast' => ['class C { public array $a = (array) 42; }'],
            'object cast in parameter' => ['function f(object $o = (object) ["x" => 1]) {}'],
            'dynamic closure body' => ['const F = static function ($x) { $g = fn($y) => $y; return $g($x); };'],
            'dynamic static local' => ['function f() { static $x = getValue(); }'],
        ];
    }

    #[DataProvider('validCases')]
    public function testValidConstantExpressionsAndRoundTrips(string $body): void
    {
        $source = '<?php ' . $body;
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source);
        self::assertFalse($result->hasErrors(), $source);
        self::assertNotNull($result->ast);

        $oracle = (new ParserFactory())->createForNewestSupportedVersion();
        $dumper = new NodeDumper(['dumpComments' => false, 'dumpPositions' => false]);
        $printed = (new PrettyPrinter(strict: true))->printFile($result->ast);

        self::assertSame(
            $dumper->dump($oracle->parse($source) ?? []),
            $dumper->dump($oracle->parse($printed) ?? []),
            $source,
        );
    }

    /** @return array<string, array{string}> */
    public static function invalidCases(): array
    {
        return [
            'nonstatic closure' => ['const F = function () {};'],
            'capturing closure' => ['const F = [static function () use ($x) {}];'],
            'arrow function' => ['const F = static fn() => 1;'],
            'attribute arrow' => ['#[A(static fn() => 1)] class C {}'],
            'dynamic callable' => ['const F = $name(...);'],
            'parenthesized constant callable' => ['const F = (NAME)(...);'],
            'instance callable' => ['const F = $obj->f(...);'],
            'dynamic static class' => ['const F = $class::f(...);'],
            'dynamic static method' => ['const F = C::$method(...);'],
            'late static binding' => ['class C { const F = static::f(...); }'],
            'regular call' => ['function f($x = strlen("x")) {}'],
            'object cast in property' => ['class C { public object $x = (object) []; }'],
            'object cast in class constant' => ['class C { const X = (object) []; }'],
            'variable in scalar cast' => ['const X = (int) $x;'],
            'pipe in initializer' => ['const X = "x" |> strlen(...);'],
        ];
    }

    #[DataProvider('invalidCases')]
    public function testInvalidConstantExpressionReportsStableSemanticDiagnostic(string $body): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $source = '<?php ' . $body;
        $syntax = $parser->parse($source, new ParseConfig(typeCheck: false));
        self::assertFalse($syntax->hasErrors(), $source);

        $result = $parser->parse($source);
        self::assertContains(DiagnosticCode::INVALID_CONSTANT_EXPRESSION, array_map(static fn($d): int => $d->code, $result->diagnostics->errors()), $source);
        self::assertFalse($parser->parse('<?php const F = strlen(...);')->hasErrors());
    }
}
