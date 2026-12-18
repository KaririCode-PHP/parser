<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PhpParser\NodeDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PrinterSemanticRoundTripTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function cases(): array
    {
        return [
            'unscoped declare' => ['declare(ticks=1); echo 1;'],
            'empty scoped declare' => ['declare(ticks=1) {} echo 1;'],
            'empty alternative declare' => ['declare(ticks=1): enddeclare; echo 1;'],
            'nonempty scoped declare' => ['declare(ticks=1) { echo 1; } echo 2;'],
            'multiple attribute groups' => ['#[A(1)] #[B] class C { #[D] #[E(2)] public function f(#[P] #[Q] int $x): int { return $x; } }'],
            'attribute on anonymous class' => ['$o = new #[A] class {};'],
            'readonly anonymous class' => ['$o = new readonly class {};'],
            'final property' => ['class C { final public int $x = 1; }'],
            'abstract property' => ['abstract class C { abstract public int $x { get; } }'],
            'final hook' => ['class C { public int $x { final get => 1; } }'],
            'reference returning closure' => ['$f = function &() use (&$x) { return $x; };'],
            'nullable and intersection types' => ['function f(A&B $x, ?C $y): A&B { return $x; }'],
            'union types' => ['function f(int|string $x): int|string { return $x; }'],
            'callable property versus method' => ['($o->callback)(); $o->callback(); (C::$callback)(); C::$callback();'],
            'trait final alias' => ['trait T { public function f() {} } class C { use T { f as final g; } }'],
            'nested switch and match' => ['function f($x) { switch ($x) { case 1: return match ($x) { 1 => 2, default => 3 }; default: return 0; } }'],
            'dynamic static names' => ['C::{$name}(); C::{$constant}; $o->{$name}();'],
            'static and readonly property modifiers' => ['class C { static int $a = 1; readonly int $b; }'],
            'new of a parenthesized constant' => ['$a = new (FOO); $b = new FOO;'],
            'new of a parenthesized call' => ['$a = new (f()); $b = new ($this->m()); $c = new (A::m()); $d = (new (f()))->p;'],
            'new of a variable with fetches' => ['$a = new $b->c[0]->d; $e = new A::$f; $g = new $h::$i; $j = new ($k);'],
            'new of another expression' => ['$a = new (\'std\' . $c); $d = new (new E); $f = new ($g ?? \'H\');'],
        ];
    }

    #[DataProvider('cases')]
    #[Test]
    public function reprintPreservesIndependentOracleAndIsIdempotent(string $body): void
    {
        $source = '<?php ' . $body;
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false);
        $printer = new PrettyPrinter(strict: true);
        $first = $parser->parse($source, $config);
        self::assertFalse($first->hasErrors(), $body);
        self::assertInstanceOf(Node::class, $first->ast);
        $printed = $printer->printFile($first->ast);

        $oracle = (new ParserFactory())->createForNewestSupportedVersion();
        $dumper = new NodeDumper(['dumpComments' => false, 'dumpPositions' => false]);
        self::assertSame($dumper->dump($oracle->parse($source) ?? []), $dumper->dump($oracle->parse($printed) ?? []), $printed);

        $second = $parser->parse($printed, $config);
        self::assertFalse($second->hasErrors(), $printed);
        self::assertInstanceOf(Node::class, $second->ast);
        self::assertSame($printed, $printer->printFile($second->ast));
    }
}
