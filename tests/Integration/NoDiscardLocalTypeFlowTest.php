<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NoDiscardLocalTypeFlowTest extends TestCase
{
    private const string CLASSES = 'class C { #[\NoDiscard] public function f(): int { return 1; } } class D { public function f(): int { return 2; } } ';

    /** @return array<string, array{string, int}> */
    public static function cases(): array
    {
        return [
            'direct assignment' => ['$a = new C(); $a->f();', 1],
            'simple copy' => ['$a = new C(); $b = $a; $b->f();', 1],
            'copy chain' => ['$a = new C(); $b = $a; $c = $b; $c->f();', 1],
            'reassignment changes type' => ['$a = new C(); $a = new D(); $a->f();', 0],
            'reassignment restores type' => ['$a = new D(); $a = new C(); $a->f();', 1],
            'scalar invalidates' => ['$a = new C(); $a = 1; $a->f();', 0],
            'unknown call invalidates' => ['$a = new C(); mutate($a); $a->f();', 0],
            'second call invalidates' => ['$a = new C(); $a->f(); $a->f();', 1],
            'reference assignment invalidates' => ['$a = new C(); $b =& $a; $b->f();', 0],
            'unset invalidates' => ['$a = new C(); unset($a); $a->f();', 0],
            'variable variable invalidates' => ['$a = new C(); $$name = new D(); $a->f();', 0],
            'branch invalidates' => ['$a = new C(); if ($flag) { $a = new D(); } $a->f();', 0],
            'branch local assignment' => ['if ($flag) { $a = new C(); $a->f(); } $a->f();', 1],
            'loop local assignment' => ['while ($flag) { $a = new C(); $a->f(); } $a->f();', 1],
            'no incoming loop fact' => ['$a = new C(); while ($flag) { $a->f(); }', 0],
            'label invalidates' => ['$a = new C(); target: $a->f();', 0],
            'method body' => ['class Host { public function run(): void { $a = new C(); $a->f(); } }', 1],
            'function body' => ['function run(): void { $a = new C(); $a->f(); }', 1],
            'closure scope isolation' => ['$a = new C(); $fn = function () use ($a) { $a->f(); };', 0],
            'closure own assignment' => ['$fn = function () { $a = new C(); $a->f(); };', 1],
            'consumed result' => ['$a = new C(); $v = $a->f();', 0],
            'void cast' => ['$a = new C(); (void) $a->f();', 0],
            'callable creation' => ['$a = new C(); $a->f(...);', 0],
            'nullsafe call' => ['$a = new C(); $a?->f();', 1],
            'unknown class' => ['$a = new External(); $a->f();', 0],
            'known alias' => ['use C as Alias; $a = new Alias(); $a->f();', 1],
            'lexical self' => ['class Host extends C { public function run(): void { $a = new self(); $a->f(); } }', 1],
            'open late static binding' => ['class Host extends C { public function run(): void { $a = new static(); $a->f(); } }', 0],
            'final late static binding' => ['final class Host extends C { public function run(): void { $a = new static(); $a->f(); } }', 1],
        ];
    }

    #[DataProvider('cases')]
    #[Test]
    public function localObjectFacts(string $body, int $expected): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse('<?php ' . self::CLASSES . $body);
        self::assertFalse($result->hasErrors(), $body);
        self::assertCount($expected, array_filter(
            $result->diagnostics->all(),
            static fn(Diagnostic $d): bool => $d->code === DiagnosticCode::DISCARDED_RETURN_VALUE,
        ), $body);
    }
}
