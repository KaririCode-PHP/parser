<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Round-trip idempotence ───────────────────────────────────────────
//
// print(parse(print(parse(x)))) = print(parse(x)).
// The corpus run in SPEC-003 additionally checks, with nikic/php-parser
// as oracle, that the reprint is semantically equal to the original.

final class RoundTripTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function snippets(): array
    {
        return [
            'semantic parentheses'   => ['if (($x = f()) !== null) { ($this->cb)(); }'],
            'dynamic member names'   => ['$o->{$p}; $o->$q(); Foo::{$c}; Foo::$m();'],
            'heredoc and nowdoc'     => ["\$a = <<<EOT\n  x {\$y}\n  EOT;\n\$b = <<<'N'\nraw\nN;"],
            'property hooks'         => ['class A { public private(set) int $x = 0 { get => $this->x; set => $value; } }'],
            'enum with interface'    => ['enum S: string implements L { case A = "a"; const D = self::A; public function l(): string { return $this->value; } }'],
            'attributes'             => ['#[A(1), B] final class C { #[D] public function f(#[E] int $x = 1): void {} }'],
            'closures'               => ['$f = static function (int &$a, ...$r) use (&$b): ?int { return $a; }; $g = fn&($x) => $x;'],
            'match and named args'   => ['$r = match (true) { $a, $b => f(x: 1), default => strlen(...) };'],
            'anonymous class'        => ['$o = new readonly class(1) extends P implements I { public function __construct(public int $x) {} };'],
            'alternative syntax'     => ['if ($a): echo 1; elseif ($b): echo 2; else: echo 3; endif; foreach ($l as $k => &$v): endforeach;'],
            'implicit visibility'    => ['class A { const X = 1; var $y; function z() {} }'],
            'dnf types'              => ['function f((A&B)|null $x, int|string ...$y): static|false {}'],
            'use groups'             => ['use A\{B, C as D}; use function E\f; const G = 1, H = 2;'],
            'typed use lists'        => ['use function a, b as c; use const D, E; use function X\{y, z}; use F\{function g, const H, I};'],
            'static variables'       => ['function f() { static $a = 1, $b; }'],
            'interpolation'          => ['$s = "a {$o->p} $b[0] ${c}" . `ls $d`;'],
            'comments'               => ["/** f */ #[A] /** g */ function f(/** p */ int \$a, // q\n \$b) { // s\n return \$a; } class C { /* m */ public int \$x { /* h */ get => 1; } } switch (\$x) { /* c */ case 1: break; }"],
        ];
    }

    #[DataProvider('snippets')]
    #[Test]
    public function printIsIdempotent(string $code): void
    {
        $parser  = new PhpParser();
        $printer = new PrettyPrinter();
        $config  = new ParseConfig(bind: false, typeCheck: false);

        $first = $parser->parse("<?php {$code}", $config);
        self::assertSame([], $first->diagnostics->errors());
        self::assertNotNull($first->ast);
        $once  = $printer->printFile($first->ast);

        $second = $parser->parse($once, $config);
        self::assertSame([], $second->diagnostics->errors(), $once);
        self::assertNotNull($second->ast);
        self::assertSame($once, $printer->printFile($second->ast));
    }
}
