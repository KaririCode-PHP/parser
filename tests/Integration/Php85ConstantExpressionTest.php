<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PhpParser\NodeDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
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
            'a quoted function name' => ['const F = ("strlen")(...);'],
            'a heredoc function name' => ["const F = (<<<X\nstrlen\nX)(...);"],
            'static callable' => ['class C { const F = self::f(...); public static function f() {} }'],
            'scalar cast' => ['const X = (int) "42", Y = (string) 42;'],
            'array cast' => ['class C { public array $a = (array) 42; }'],
            'object cast in parameter' => ['function f(object $o = (object) ["x" => 1]) {}'],
            'dynamic closure body' => ['const F = static function ($x) { $g = fn($y) => $y; return $g($x); };'],
            'dynamic static local' => ['function f() { static $x = getValue(); }'],
        ];
    }

    #[DataProvider('validCases')]
    #[Test]
    public function validConstantExpressionsAndRoundTrips(string $body): void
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

    /** @return array<string, array{string, string}> */
    public static function diagnosticReasons(): array
    {
        return [
            'instance callable' => ['const F = $obj->f(...);', 'Constant expression contains invalid operations'],
            'instance partial application' => ['const F = $obj->f(?);', 'Constant expression contains invalid operations'],
            'dynamic function' => ['const F = $name(...);', 'Cannot use dynamic function name in constant expression'],
            'an integer function name' => ['const F = (0)(...);', 'Illegal function name'],
            'a float function name of a partial application' => ['const F = (1.5)(?);', 'Illegal function name'],
            'a negative number is no literal' => ['const F = (-1)(...);', 'Cannot use dynamic function name in constant expression'],
            'a constant is no literal' => ['const F = (true)(...);', 'Cannot use dynamic function name in constant expression'],
            'dynamic function of a partial application' => ['const F = $name(?);', 'Cannot use dynamic function name in constant expression'],
            'dynamic class of a partial application' => ['const F = $class::f(?);', 'Cannot use dynamic class name in constant expression'],
            'dynamic class' => ['const F = $class::f(...);', 'Cannot use dynamic class name in constant expression'],
            'dynamic method' => ['const F = C::$method(...);', 'Cannot use dynamic method name in constant expression'],
            'nonstatic closure' => ['const F = function () {};', 'Closures in constant expressions must be static'],
            'capture' => ['const F = static function () use ($x) {};', 'Cannot use(...) variables in constant expression'],
            'arrow' => ['const F = static fn() => 1;', 'Constant expression contains invalid operations'],
            'property cast' => ['class C { public object $x = (object) []; }', 'Object casts are not supported in this context'],
            'late static binding' => ['class C { const F = static::f(...); }', '"static" is not allowed in compile-time constants'],
        ];
    }

    #[DataProvider('diagnosticReasons')]
    #[Test]
    public function specificConstantExpressionReason(string $body, string $message): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse('<?php ' . $body);
        $diagnostics = array_values(array_filter(
            $result->diagnostics->errors(),
            static fn($d): bool => $d->code === DiagnosticCode::INVALID_CONSTANT_EXPRESSION,
        ));

        self::assertCount(1, $diagnostics);
        self::assertSame($message, $diagnostics[0]->message);
    }

    #[DataProvider('invalidCases')]
    #[Test]
    public function invalidConstantExpressionReportsStableSemanticDiagnostic(string $body): void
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
