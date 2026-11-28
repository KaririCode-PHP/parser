<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Conformance;

use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// ── Invalid Syntax — every snippet is rejected by `php -l` (PHP 8.4) ──
//
// A tolerant parser must still report: accepting invalid code silently
// is the failure mode this suite guards against (SPEC-001).

final class InvalidSyntaxTest extends TestCase
{
    /** @return array<string, array{string, int}> */
    public static function invalidSnippets(): array
    {
        return [
            'chained comparison'        => ['1 < 2 > 1;', 9122],
            'chained equality'          => ['$a == $b == $c;', 9122],
            'spaceship then equality'   => ['$a <=> $b == $c;', 9122],
            'nested ternary'            => ['$a ? $b : $c ? $d : $e;', 9120],
            'missing rhs'               => ['$x = ;', 9101],
            'unclosed call'             => ['foo(;', 9101],
            'missing paren in if'       => ['if ($a { }', 9101],
            'anonymous function stmt'   => ['function (;', 9101],
            'class without name'        => ['class { }', 9101],
            'unclosed array'            => ['$a = [1, 2;', 9101],
            'missing semicolon'         => ['echo 1 echo 2;', 9110],
            'empty match arm'           => ['match ($x) { 1 => }', 9101],
            'arrow fn without body'     => ['fn($x) => ;', 9101],
            'method without name'       => ['class A { public function }', 9101],
            'member access without name'=> ['$a->;', 9101],
            'new without class'         => ['new ;', 9101],
            'unclosed block'            => ['while ($x) { ', 9101],
            'hook without expression'   => ['class A { public int $x { get => }; }', 9101],
            'dangling operator'         => ['$a = 1 +;', 9101],
            'use without name'          => ['use ;', 9101],
        ];
    }

    #[DataProvider('invalidSnippets')]
    public function testInvalidCodeIsReported(string $code, int $expectedCode): void
    {
        $errors = (new PhpParser())->parse("<?php {$code}", new ParseConfig(bind: false, typeCheck: false))->diagnostics->errors();

        $this->assertNotSame([], $errors, "Accepted invalid code: {$code}");
        $this->assertSame($expectedCode, $errors[0]->code);
    }
}
