<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\ValueObject\Diagnostic;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Budget accounting is part of the parser's contract: a budgeted parse
 * reaches the same checkpoints (every one asks the cancellation callback)
 * and the same recursion depth whatever path the unbudgeted parse takes.
 * The figures are those of the parser before the indexed path, measured
 * on each source (a name binder runs where binding is on) for Php85, whose
 * budgeted parse also walks the compatibility rules, and for Php86, the
 * default; a change to any of them is a change of observable cancellation
 * and limit behaviour.
 */
final class BudgetAccountingContractTest extends TestCase
{
    /** @return array<string, array{string, bool, int, int, int}> source, bind, checkpoints on Php85 and on Php86, least recursion depth */
    public static function sources(): array
    {
        return [
            'missing operand' => ['<?php $a = ;', false, 29, 24, 3],
            'variables' => ['<?php $a; $b; $c; $d;', false, 57, 48, 3],
            'variable variables' => ['<?php $$a; ${\'b\'};', false, 43, 37, 4],
            'names and literals' => ['<?php FOO; 1; 2.5; true;', false, 53, 44, 2],
            'strings' => ['<?php \'x\'; "y"; "a $b"; `ls`;', false, 70, 58, 4],
            'prefix operators and arrays' => ['<?php -1; [1, 2]; !$a;', false, 73, 60, 4],
            'binary operators and assignment' => ['<?php $a = $b + $c * 2; $d ??= $e;', false, 76, 63, 5],
            'calls and members' => ['<?php f($a, ...$b); $o->m(1)->p; A::c(2); A::$d;', false, 115, 95, 4],
            'attributed closures' => ['<?php $x = #[A] fn() => 1; $y = #[B] static function () {};', false, 83, 68, 4],
            'clone tails' => ['<?php clone($a)->b; clone($a)[0]; clone($a)->c = 1;', false, 106, 90, 4],
            'typed function' => ['<?php function f(int $a, ?A $b = null, A|B $c = 1): A&B { return $a; }', false, 98, 80, 4],
            'class with members' => ['<?php class A { public int $x = 1; public function m(): void {} }', false, 51, 43, 2],
            'statements' => ['<?php if ($a) { echo 1; } else { echo 2; } while ($b) { break; } foreach ($c as $k => $v) {}', false, 122, 104, 4],
            'match and placeholders' => ['<?php $r = match ($x) { 1, 2 => \'a\', default => \'b\' }; $f = f(?, 1); $g = g(...);', false, 142, 117, 5],
            // A method call creating a closure polls each node of its nullsafe
            // chain, and of a name that may join into `$this`.
            'method placeholders' => ['<?php $f = $o->p[0]->m(?); $g = $this?->q->n(...); $h = ${"th" . "is"}?->r(...);', false, 161, 135, 6],
            'php 8.6 syntax' => ['<?php $f = f(...,); $o = new readonly class { public int $x = 1; };', false, 85, 70, 4],
            'void casts' => ['<?php (void) f(); (void) $a->m();', false, 52, 43, 3],
            'references' => ['<?php $a = &$b; $c = [&$d, &$e->f]; foreach ($g as &$h) {}', false, 127, 105, 6],
            // Over a thousand reads apart: every read the streaming cursor counts shows.
            'many declared names' => ['<?php ' . \str_repeat('const A = 1; ', 1100), false, 15437, 13236, 2],
            'many tags' => ['<?php ' . \str_repeat('?><?php ', 1100), false, 4427, 4426, 1],
            'many declared functions' => ['<?php ' . \str_repeat('function f() {} ', 1100), false, 13251, 11050, 1],
            // The scan of an interpolation reaches checkpoints of its own.
            'long interpolation' => ['<?php "{$a[' . \str_repeat(' ', 5000) . ']}";', false, 44, 39, 4],
            // ADR-015: attaching comments reads no token, so a commented
            // source reaches the checkpoints main reached before comments.
            'commented declarations' => ["<?php\n/** File. */\nnamespace N;\n// use\nuse A\\B;\n/** C. */\n#[A] /** after */ final class C extends B {\n    /** @var int */\n    public int \$x = 1, \$y = 2;\n    // m\n    public function m(/** p */ int \$a, # q\n        \$b): int { /** @var int \$c */ \$c = 1; return \$c; }\n    public int \$h { /** g */ get => 1; }\n}\n", false, 158, 129, 4],
            'commented statements' => ["<?php\n// a\n\$a = 1; /* b */ if (\$a) { // c\n echo 1; } switch (\$a) { /* d */ case 1: break; // e\n default: } do /* f */ g(); while (0); f(/* inner */ \$a, [/* item */ 1]); // tail\n", false, 169, 141, 4],
            'many comments' => ['<?php ' . \str_repeat("/** d */ const A = 1; // x\n", 400), false, 5624, 4823, 2],
            'bound class' => ['<?php namespace N; use A\B; class C extends B { public function m(int $x): int { return $x + 1; } } function f() { return new C(); }', true, 131, 112, 4],
            'bound statements' => ['<?php $a = 1; if ($a) { $b = f($a); } foreach ([1, 2] as $v) { echo $v; }', true, 168, 144, 7],
        ];
    }

    #[DataProvider('sources')]
    #[Test]
    public function budgetedParseReachesTheMeasuredCheckpoints(string $source, bool $bind, int $php85, int $php86, int $depth): void
    {
        foreach ([[PhpVersion::Php85, $php85], [PhpVersion::Php86, $php86]] as [$target, $checkpoints]) {
            $checks = 0;
            $limits = new ResourceLimits(cancellationProbe: static function () use (&$checks): bool {
                ++$checks;

                return false;
            });

            $result = self::parser($bind)->parse($source, new ParseConfig(bind: $bind, typeCheck: false, limits: $limits, targetVersion: $target));

            self::assertNotNull($result->ast);
            self::assertSame($checkpoints, $checks, $target->name);
        }
    }

    #[DataProvider('sources')]
    #[Test]
    public function budgetedParseNeedsTheMeasuredRecursionDepth(string $source, bool $bind, int $php85, int $php86, int $depth): void
    {
        $parser = self::parser($bind);

        self::assertNotContains('Resource limit exceeded: parser recursion', self::errors($parser, $source, $bind, $depth));
        self::assertContains('Resource limit exceeded: parser recursion', self::errors($parser, $source, $bind, $depth - 1));
    }

    private static function parser(bool $bind): PhpParser
    {
        return $bind ? new PhpParser(new NameBinder()) : new PhpParser();
    }

    /** @return list<string> */
    private static function errors(PhpParser $parser, string $source, bool $bind, int $depth): array
    {
        $result = $parser->parse($source, new ParseConfig(bind: $bind, typeCheck: false, limits: new ResourceLimits(maxRecursionDepth: $depth)));

        return \array_map(static fn(Diagnostic $diagnostic): string => $diagnostic->message, $result->diagnostics->errors());
    }
}
