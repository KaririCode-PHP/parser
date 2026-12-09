<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Diagnostic\Diagnostic;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalDeclarationRulesTest extends TestCase
{
    /** @return iterable<string, array{string, ?int}> */
    public static function cases(): iterable
    {
        $enum = DiagnosticCode::INVALID_ENUM_MEMBER;
        $param = DiagnosticCode::INVALID_PARAMETER_NAME;
        $argument = DiagnosticCode::INVALID_ARGUMENT_ORDER;
        $type = DiagnosticCode::INVALID_DECLARATION_TYPE;
        $never = DiagnosticCode::INVALID_NEVER_RETURN;

        yield 'unit enum property' => ['enum E { public int $x; }', $enum];
        yield 'unit enum value' => ['enum E { case A = 1; }', $enum];
        yield 'backed enum missing value' => ['enum E: int { case A; }', $enum];
        yield 'unit enum' => ['enum E { case A; public function f(): int { return 1; } }', null];
        yield 'backed enum' => ['enum E: int { case A = 1; }', null];
        yield 'this parameter' => ['function f($this) {}', $param];
        yield 'global parameter' => ['function f($GLOBALS) {}', $param];
        yield 'server parameter' => ['function f($_SERVER) {}', $param];
        yield 'ordinary parameter' => ['function f($_server, $argc, $http_response_header) {}', null];
        yield 'function positional after named' => ['f(a: 1, 2);', $argument];
        yield 'method positional after named' => ['$o->f(a: 1, 2);', $argument];
        yield 'static positional after named' => ['C::f(a: 1, 2);', $argument];
        yield 'constructor positional after named' => ['new C(a: 1, 2);', $argument];
        yield 'unpack after named' => ['f(a: 1, ...$args);', $argument];
        yield 'named after positional' => ['f(1, b: 2);', null];
        yield 'named after unpack' => ['f(...$args, b: 2);', null];
        yield 'all named' => ['f(a: 1, b: 2);', null];
        yield 'nullable mixed' => ['function f(?mixed $x) {}', $type];
        yield 'nullable null' => ['function f(?null $x) {}', $type];
        yield 'nullable void' => ['function f(): ?void {}', $type];
        yield 'nullable never' => ['function f(): ?never {}', $type];
        yield 'mixed union' => ['function f(mixed|int $x) {}', $type];
        yield 'void union' => ['function f(): void|int {}', $type];
        yield 'never union' => ['function f(): never|int {}', $type];
        yield 'duplicate case insensitive' => ['function f(int|INT $x) {}', $type];
        yield 'iterable array' => ['function f(iterable|array $x) {}', $type];
        yield 'bool false' => ['function f(bool|false $x) {}', $type];
        yield 'bool true' => ['function f(bool|true $x) {}', $type];
        yield 'true false' => ['function f(true|false $x) {}', $type];
        yield 'intersection builtin' => ['function f(int&X $x) {}', $type];
        yield 'DNF builtin' => ['function f((X&int)|null $x) {}', $type];
        yield 'mixed standalone' => ['function f(mixed $x) {}', null];
        yield 'nullable class' => ['function f(?X $x) {}', null];
        yield 'union' => ['function f(int|string $x) {}', null];
        yield 'intersection' => ['function f(X&Y $x) {}', null];
        yield 'DNF' => ['function f((X&Y)|null $x) {}', null];
        yield 'catch union of class names' => ['try {} catch (X|Exception $e) {}', null];
        yield 'never return' => ['function f(): never { return; }', $never];
        yield 'never value return' => ['function f(): never { return 1; }', $never];
        yield 'never conditional return' => ['function f(): never { if (false) return; throw new Exception; }', $never];
        yield 'never method' => ['class C { public function f(): never { return; } }', $never];
        yield 'never closure' => ['$f = function (): never { return; };', $never];
        yield 'never throw' => ['function f(): never { throw new Exception; }', null];
        yield 'nested closure may return' => ['function f(): never { $f = function () { return 1; }; throw new Exception; }', null];
        yield 'nested function may return' => ['function f(): never { function g() { return 1; } throw new Exception; }', null];
        yield 'arrow never throw' => ['$f = fn (): never => throw new Exception;', null];
    }

    public function testCatchKeywordNameDoesNotAcquireATypeDiagnostic(): void
    {
        // Zend permits mixed as a catch class name. The existing syntax path
        // rejects it; the new declaration checks must not add a type error.
        $source = '<?php try {} catch (mixed|Exception $e) {}';
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $target) {
            $plain = (new PhpParser())->parse($source, new ParseConfig(targetVersion: $target));
            $checked = $parser->parse($source, new ParseConfig(targetVersion: $target));
            $codes = static fn(ParseResult $result): array => array_map(static fn(Diagnostic $diagnostic): int => $diagnostic->code, $result->diagnostics->errors());
            self::assertSame($codes($plain), $codes($checked));
            self::assertNotContains(DiagnosticCode::INVALID_DECLARATION_TYPE, $codes($checked));
        }
    }

    #[DataProvider('cases')]
    public function testLocalRulesAcrossTargets(string $code, ?int $expected): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $target) {
            $result = $parser->parse('<?php ' . $code, new ParseConfig(targetVersion: $target));
            $codes = array_map(static fn(Diagnostic $diagnostic): int => $diagnostic->code, $result->diagnostics->errors());
            if ($expected === null) {
                self::assertSame([], $codes, $target->name . ': ' . $code);
            } else {
                self::assertContains($expected, $codes, $target->name . ': ' . $code);
            }
        }
    }
}
