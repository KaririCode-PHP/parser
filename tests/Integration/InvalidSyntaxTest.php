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

    #[DataProvider('invalidSnippets')]
    #[Test]
    public function invalidCodeIsReported(string $code, int $expectedCode): void
    {
        $errors = (new PhpParser())->parse("<?php {$code}", new ParseConfig(bind: false, typeCheck: false))->diagnostics->errors();

        self::assertNotSame([], $errors, "Accepted invalid code: {$code}");
        self::assertSame($expectedCode, $errors[0]->code);
    }
}
