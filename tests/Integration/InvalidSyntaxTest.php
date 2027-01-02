<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Invalid Syntax — every snippet is rejected by `php -l` (PHP 8.4) ─
//
// A tolerant parser must still report: accepting invalid code silently
// is the failure mode this suite guards against (SPEC-001).

final class InvalidSyntaxTest extends TestCase
{
    /** @return array<string, array{string, int}> */
    public static function invalidSnippets(): array
    {
        return [
            'chained comparison'        => ['1 < 2 > 1;', 9622],
            'chained equality'          => ['$a == $b == $c;', 9622],
            'spaceship then equality'   => ['$a <=> $b == $c;', 9622],
            'nested ternary'            => ['$a ? $b : $c ? $d : $e;', 9620],
            'missing rhs'               => ['$x = ;', 9601],
            'unclosed call'             => ['foo(;', 9601],
            'missing paren in if'       => ['if ($a { }', 9601],
            'anonymous function stmt'   => ['function (;', 9601],
            'class without name'        => ['class { }', 9601],
            'unclosed array'            => ['$a = [1, 2;', 9601],
            'missing semicolon'         => ['echo 1 echo 2;', 9610],
            'empty match arm'           => ['match ($x) { 1 => }', 9601],
            'arrow fn without body'     => ['fn($x) => ;', 9601],
            'method without name'       => ['class A { public function }', 9601],
            'member access without name' => ['$a->;', 9601],
            'new without class'         => ['new ;', 9601],
            'unclosed block'            => ['while ($x) { ', 9601],
            'hook without expression'   => ['class A { public int $x { get => }; }', 9601],
            'dangling operator'         => ['$a = 1 +;', 9601],
            'use without name'          => ['use ;', 9601],
            'attributes on a variable'  => ['$y = #[A] $x;', 9601],
            'attributes on a call statement' => ['#[A] f();', 9601],
            'attributes on a static member' => ['$y = #[A] static::$x;', 9601],
            'attributes on a static call statement' => ['#[A] static::f();', 9601],
            'attributes on an argument' => ['f(#[A] 1);', 9601],
            'return type cut off by the end' => ['function f():', 9601],
        ];
    }

    /**
     * Forms that the parser took for valid code up to 5.1.0.
     *
     * @return array<string, array{string, int}>
     */
    public static function formsOnceAccepted(): array
    {
        return [
            'attribute group without attributes' => ['#[] function f() {}', 9601],
            'import of a reserved word' => ['use class;', 9601],
            'import of a reserved word with an alias' => ['use echo as E;', 9601],
            'import of `static`' => ['use static;', 9601],
            'import of a function with a reserved word' => ['use function echo;', 9601],
            'import of a constant with a reserved word' => ['use const class;', 9601],
            'import relative to the namespace' => ['use namespace\\A;', 9601],
            'import of `enum` with an alias' => ['use enum as E;', 9601],
            'group import behind another' => ['use A, B\\{C};', 9601],
            '`static` as a value' => ['$a = static;', 9601],
            '`static` as an argument' => ['f(static);', 9601],
            '`static` as an operand' => ['$a = !static + 1;', 9601],
            '`static` in an array' => ['$a = [static];', 9601],
            '`static` as a statement' => ['function f() { static ; }', 9601],
            '`readonly` as a constant' => ['$a = readonly;', 9601],
            '`readonly` as a class' => ['$a = readonly::X;', 9601],
            '`enum` before an operator that is a word' => ['$a = enum and 1;', 9601],
            '`enum` before `instanceof`' => ['if (!enum instanceof A) {}', 9601],
            '`enum` before `as`' => ['foreach (enum as $a) {}', 9601],
            '`enum` as a class before a word' => ['$a instanceof enum and 1;', 9601],
            'parameter without a name' => ['function f(array $ = []) {}', 9601],
            'promoted parameter without a name' => ['class A { function __construct(public int $) {} }', 9601],
            'property without a name' => ['class A { public $; }', 9601],
            'caught variable without a name' => ['try { } catch (E $) { }', 9601],
            'closure variable without a name' => ['$f = function () use ($) {};', 9601],
            'closure without the variables it uses' => ['$f = function () use () {};', 9601],
            'enum case named by an operator' => ['enum E { case ~; }', 9601],
            'enum case named by a string' => ['enum E: string { case "a" = "b"; }', 9601],
            'enum case with a qualified name' => ['enum E { case A\\B; }', 9601],
            'enum case named by a variable' => ['enum E { case $a; }', 9601],
            'attributes on a named class' => ['$x = new #[A] C();', 9601],
            'attributes on a dynamic class' => ['$x = new #[A] $c;', 9601],
            'assignment to an `instanceof`' => ['$r = $a instanceof $b = $c;', 9624],
            'increment of an `instanceof`' => ['$a instanceof $b++;', 9624],
            'call on an `instanceof`' => ['$r = $a instanceof $b->c($d);', 9601],
            '`instanceof` a call' => ['$a instanceof f();', 9601],
            '`instanceof` a class constant' => ['$a instanceof A::B;', 9601],
            '`instanceof` a string' => ['$a instanceof "A";', 9601],
            '`instanceof` a number' => ['$a instanceof 1;', 9601],
            '`instanceof` an array' => ['$a instanceof [];', 9601],
            '`instanceof` a new object' => ['$a instanceof new A;', 9601],
            '`instanceof readonly`' => ['$a instanceof readonly;', 9601],
            'comma before the first semicolon of `for`' => ['for ($i = 0,; $i < 3; $i++) {}', 9601],
            'comma before the second semicolon of `for`' => ['for (; $a,;) {}', 9601],
            'comma at the end of `for`' => ['for (;; $a++,) {}', 9601],
            'comma at the end of `global`' => ['function f() { global $a, ; }', 9601],
            'comma at the end of `static`' => ['function f() { static $a, ; }', 9601],
            '`global` without variables' => ['function f() { global ; }', 9601],
            '`unset` without variables' => ['unset();', 9601],
            '`isset` without variables' => ['$a = isset();', 9601],
            '`declare` without directives' => ['declare();', 9601],
            '`goto` a reserved word' => ['goto class;', 9601],
            '`else if` in the alternative syntax' => ['if (1): else if (2): endif; endif;', 9601],
            'braces after `else` in the alternative syntax' => ['if (1): else { } endif;', 9601],
            'braces after `elseif` in the alternative syntax' => ['if (1): elseif (2) { } endif;', 9601],
        ];
    }

    /**
     * The valid forms beside them: `php -l` accepts each.
     *
     * @return array<string, array{string}>
     */
    public static function validNeighbours(): array
    {
        return [
            'imports of words that are not reserved' => ['use enum; use int as I; use self\\A;'],
            'group import with a leading separator' => ['use \\A\\{B, function c};'],
            'class of a late static binding' => ['class A { function f($a) { return $a instanceof static ? static::class : new static; } }'],
            'function and constant with a soft keyword' => ['readonly(); enum(); $a = enum + enum::X;'],
            '`instanceof` with every class that `new` takes' => ['$a instanceof enum; $a instanceof $b->c[0]::$d; $a instanceof ${"b"}; $a instanceof ("A" . $b);'],
            'attributes of an anonymous class' => ['new #[A,] #[B(1)] readonly class {};'],
            'comma at the end of the lists that allow one' => ['isset($a, $b,); unset($a, $b,); $f = function () use ($a, &$b,) {};'],
            '`for` without expressions' => ['for (;;) {}'],
            '`for` with several expressions' => ['for ($a = 1, $b = 2; $a, $b; $a++, $b++) {}'],
            'dynamic names in `global`' => ['function f() { global $a, $$b, ${"c"}; static $d, $e = 1; }'],
            'enum cases named by reserved words' => ['enum E { case For; case List; case readonly; case enum; }'],
            'nested alternative syntax' => ['if (1): if (2): endif; elseif (3): else: if (4): else: endif; endif;'],
            '`else if` with braces' => ['if (1) { } else if (2) { } else { }'],
        ];
    }

    #[DataProvider('invalidSnippets')]
    #[DataProvider('formsOnceAccepted')]
    #[Test]
    public function invalidCodeIsReported(string $code, int $expectedCode): void
    {
        $errors = (new PhpParser())->parse("<?php {$code}", new ParseConfig(bind: false, typeCheck: false))->diagnostics->errors();

        self::assertNotSame([], $errors, "Accepted invalid code: {$code}");
        self::assertSame($expectedCode, $errors[0]->code);
    }

    #[DataProvider('validNeighbours')]
    #[Test]
    public function validCodeIsNotReported(string $code): void
    {
        self::assertSame([], (new PhpParser())->parse("<?php {$code}", new ParseConfig(bind: false, typeCheck: false))->diagnostics->errors());
    }
}
