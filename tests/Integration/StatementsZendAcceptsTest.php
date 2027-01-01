<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\DeclareNode;
use KaririCode\Parser\Core\AST\Stmt\HaltCompilerNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\NodeDumper;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── The body of a declare and the place of __halt_compiler() ─────────
//
// Both are decided by Zend's grammar alone, so `php -l` of the PHP that
// runs the tests answers for every case, with the indexed cursor and with
// the streaming one, which a parse with limits uses.

final class StatementsZendAcceptsTest extends TestCase
{
    /** Statements that Zend takes as the body of `declare(ticks=1)`. */
    private const array BODIES = [
        'tick();', '$a = 1;', 'echo 1;', '{ f(); }', '{}', 'if (1) f();', 'while (0) f();', 'do f(); while (0);', 'for (;;) f();',
        'foreach ([] as $x) f();', 'switch (1) {}', 'return;', 'try {} catch (E $e) {}', 'throw new E;', 'goto a; a: f();', 'a: f();',
        'unset($a);', 'global $a;', 'static $a;', 'static fn() => 1;', 'static function () {};', 'static::f();', 'function () {};',
        'function &() {};', 'fn() => 1;', 'namespace\f();', 'enum();', 'enum;', 'enum::X;', 'readonly();', '#[A] function () {};',
        '#[A] fn() => 1;', '#[A] static fn() => 1;', '#[A] #[B(1, [2])] static function () {};', '#[A([1]), B] function &() {};',
        'new class {};', '-1;', '+1;', '!f();', '~1;', '@f();', '++$a;', '--$a;', '(int) $a;', '(float) $a;', '(string) $a;',
        '(bool) $a;', '(array) $a;', '(object) $a;', '[1, 2];', '(1);', 'list($a) = f();', 'array(1);', 'isset($a);', 'empty($a);',
        'eval("");', 'exit;', 'print 1;', 'include "x";', 'include_once "x";', 'require "x";', 'require_once "x";', 'clone $a;',
        'match (1) { default => 1 };', '"str";', "'str';", '`ls`;', "<<<A\nx\nA;", '1;', '1.5;', '__LINE__;', '__FILE__;', '__DIR__;',
        '__CLASS__;', '__FUNCTION__;', '__METHOD__;', '__NAMESPACE__;', '__TRAIT__;', '__PROPERTY__;', 'A::f();', 'A\B::f();', '\f();',
        'self::f();', 'parent::f();', 'true;', 'false;', 'null;', 'int();', 'float();', 'string();', 'bool();', 'void();', 'never();',
        'mixed();', 'iterable();', 'object();', 'declare(ticks=2);', 'declare(ticks=2) f();',
    ];

    /** What Zend refuses there: a declaration, for the most part, after a `;` that was forgotten. */
    private const array NO_BODIES = [
        'function f() {}', 'function &f() {}', 'class A {}', 'abstract class A {}', 'final class A {}', 'readonly class A {}',
        'final readonly class A {}', 'readonly final class A {}', 'interface I {}', 'trait T {}', 'enum E {}', 'enum E: int {}',
        'namespace A;', 'namespace {}', 'use A;', 'use function f;', 'const A = 1;', '#[A] class B {}', '#[A] function f() {}',
        '#[A] function &f() {}', '#[A([1])] #[B] final class C {}', '#[A] enum E {}', '#[A] const B = 1;', '__halt_compiler();',
        '&$a;', '* 2;', '=> 1;', 'else {}', 'case 1:', 'endif;', '}', ')', ']', ',', '. 1;', '?->a;', '::f();', 'extends;', 'var $a;', 'public $a;', '#[A]',
    ];

    /** Sources with `__halt_compiler` as the statement it is, or as a name after `->` and `${`. */
    private const array HALTS = [
        '__halt_compiler();', '__HALT_COMPILER ( ) ;', '__halt_compiler() ?>data', 'f(); __halt_compiler(); data <?php x',
        'namespace A; __halt_compiler();', '$a->__halt_compiler();', '$a?->__halt_compiler;', '"${__halt_compiler}";', '"${__halt_compiler[0]}";',
        '"{$a->__halt_compiler}";', '"$a[__halt_compiler]";', 'A\__halt_compiler();', '\__halt_compiler();',
    ];

    /** Sources that stop Zend at a `__halt_compiler` or right after it. */
    private const array MISPLACED_HALTS = [
        '$a = __halt_compiler();', 'echo __halt_compiler();', 'f(__halt_compiler());', '$a = __HALT_COMPILER;', '$a = new __halt_compiler;',
        '$a = __halt_compiler::X;', '$a = A::__halt_compiler();', 'A::__halt_compiler();', '$a = A::__halt_compiler;', '__halt_compiler;',
        '__halt_compiler: f();', 'goto __halt_compiler;', 'function __halt_compiler() {}', 'class __halt_compiler {}', 'class A extends __halt_compiler {}',
        'class A { use __halt_compiler; }', 'class A { use B { b as __halt_compiler; } }', 'class A { const __halt_compiler = 1; }',
        'function f(): __halt_compiler {}', 'use __halt_compiler;', 'use A as __halt_compiler;', 'namespace __halt_compiler;', 'const __halt_compiler = 1;',
        '$a instanceof __halt_compiler;', 'enum E { case __halt_compiler; }', 'interface I extends __halt_compiler {}', 'return __halt_compiler();',
        'if (1) __halt_compiler();', 'function f() { __halt_compiler(); }', '"{$a[__halt_compiler]}";', '"${__halt_compiler()}";', '"${a[__halt_compiler]}";',
    ];

    #[Test]
    public function theParserAcceptsWhatTheInstalledZendAccepts(): void
    {
        $cases = [];

        foreach ([[self::BODIES, 'declare(ticks=1) ', true], [self::NO_BODIES, 'declare(ticks=1) ', false], [self::HALTS, '', true], [self::MISPLACED_HALTS, '', false]] as [$sources, $before, $accepted]) {
            foreach ($sources as $source) {
                $cases["<?php\n{$before}{$source}"] = $accepted;
            }
        }

        $zend  = self::lint(\array_keys($cases));
        $wrong = [];

        foreach ($cases as $source => $accepted) {
            $verdicts = [$zend[$source], ...\array_map(static fn(ParseResult $result): bool => !$result->hasErrors(), self::parses($source))];

            if ($verdicts !== [$accepted, $accepted, $accepted]) {
                $wrong[$source] = \array_combine(['zend', 'indexed', 'streamed'], $verdicts);
            }
        }

        self::assertSame([], $wrong);
    }

    /** @return iterable<string, array{string}> */
    public static function bodies(): iterable
    {
        foreach (['tick();', 'if (1) { tick(); }', 'declare(ticks=2) tick();', '#[A] static fn() => 1;', 'namespace\tick();'] as $body) {
            yield $body => [$body];
        }
    }

    #[DataProvider('bodies')]
    #[Test]
    public function aBodyWithoutBracesIsTheOneStatementOfTheDeclare(string $body): void
    {
        foreach (self::parses("<?php declare(ticks=1) {$body} next();") as $result) {
            [$declare, $next] = self::statements($result);
            self::assertInstanceOf(DeclareNode::class, $declare);
            self::assertTrue($declare->hasBody());
            self::assertCount(1, $declare->statements());
            self::assertSame("declare(ticks=1) {$body}", \substr("<?php declare(ticks=1) {$body} next();", $declare->span()->startOffset, $declare->span()->endOffset - $declare->span()->startOffset));
            self::assertSame("next();\n", (new PrettyPrinter())->print($next));
        }
    }

    #[Test]
    public function thePrinterPutsTheBodyInBraces(): void
    {
        [$declare] = self::statements(self::parses('<?php declare(ticks=1) tick();')[0]);

        self::assertSame("declare(ticks = 1) {\n    tick();\n}\n", (new PrettyPrinter())->print($declare));
    }

    /** It is the usual mistake after `declare(strict_types=1)`, and Zend refuses a body there, whatever it is. */
    #[Test]
    #[Group('fail-closed')]
    public function aForgottenSemicolonIsReportedWhereItBelongs(): void
    {
        $cases = [
            ...\array_map(static fn(string $body): string => "declare(ticks=1) {$body}", \array_slice(self::NO_BODIES, 0, 24)),
            'declare(strict_types=1) namespace App;', 'declare(strict_types=1) tick();', 'declare(Strict_Types=1) $a = 1;', 'declare(ticks=1, strict_types=1) tick();',
        ];

        foreach ($cases as $source) {
            foreach (self::parses('<?php ' . $source) as $result) {
                $first = $result->diagnostics->errors()[0] ?? null;
                self::assertSame(DiagnosticCode::MISSING_SEMICOLON, $first?->code, $source);
                self::assertSame(6 + (int) \strpos($source, ') ') + 2, $first->span->startOffset, $source);
            }
        }
    }

    /** What follows a list that was not closed belongs to the list: it is not a body. */
    #[Test]
    public function aDeclareWhoseListIsNotClosedHasNoBody(): void
    {
        foreach (self::parses('<?php declare(a=1 b=2); f();') as $result) {
            [$declare] = self::statements($result);
            self::assertInstanceOf(DeclareNode::class, $declare);
            self::assertFalse($declare->hasBody());
            self::assertCount(1, $result->diagnostics->errors());
        }
    }

    /** Both parses took the operand for a call and the source for a valid one, although all of it after the third token was data. */
    #[Test]
    #[Group('fail-closed')]
    public function aMisplacedHaltCompilerIsReportedAtItsName(): void
    {
        foreach (['$a = __halt_compiler(); $b = ;', 'new __HALT_COMPILER;', 'class __halt_compiler {', 'A::__halt_compiler(); echo 1;'] as $source) {
            foreach (self::parses('<?php ' . $source) as $result) {
                $first = $result->diagnostics->errors()[0] ?? null;
                self::assertSame(DiagnosticCode::UNEXPECTED_TOKEN, $first?->code, $source);
                self::assertSame("Unexpected '__halt_compiler': it is a statement of the outermost scope", $first->message);
                self::assertSame([6 + (int) \stripos($source, '__halt'), 15], [$first->span->startOffset, $first->span->endOffset - $first->span->startOffset]);
            }
        }

        foreach (self::parses('<?php "x {$a[__halt_compiler]}";') as $result) {
            $errors = $result->diagnostics->errors();
            self::assertSame(["Unexpected '__halt_compiler' in interpolation"], \array_column($errors, 'message'));
            self::assertSame([13, 28], [$errors[0]->span->startOffset, $errors[0]->span->endOffset]);
        }
    }

    /** Zend stops at the first error, and recovery may have skipped the statement after it. */
    #[Test]
    public function aHaltCompilerAfterAnErrorAddsNone(): void
    {
        foreach (['<?php $a = ; __halt_compiler(); data', '<?php if (1 { __halt_compiler();', '<?php foo( __halt_compiler();'] as $source) {
            foreach (self::parses($source) as $result) {
                self::assertNotSame([], $result->diagnostics->errors());
                self::assertNotContains("Unexpected '__halt_compiler': it is a statement of the outermost scope", \array_column($result->diagnostics->errors(), 'message'), $source);
            }
        }
    }

    /** One parser reads many sources: what the last one halted says nothing of the next. */
    #[Test]
    public function aHaltCompilerIsForgottenWithItsSource(): void
    {
        $parser = new PhpParser();

        foreach ([self::indexed(), self::streamed(), self::indexed()] as $config) {
            self::assertTrue($parser->parse('<?php $a = __halt_compiler();', $config)->hasErrors());
            self::assertFalse($parser->parse('<?php $a = 1;', $config)->hasErrors());
            $valid = $parser->parse('<?php __halt_compiler();data', $config);
            self::assertFalse($valid->hasErrors());
            self::assertInstanceOf(HaltCompilerNode::class, self::statements($valid)[0]);
            self::assertTrue($parser->parse('<?php $a = __halt_compiler();', $config)->hasErrors());
        }
    }

    // ── Deep trees ───────────────────────────────────────────────────────

    /** Each level copied the text of all the levels inside it; the text is the same. */
    #[Test]
    public function aDeepTreeIsPrintedAndDumpedWhole(): void
    {
        $depth  = 400;
        $source = '<?php ' . \str_repeat('if ($a) { ', $depth) . 'f(function () { g(); });' . \str_repeat(' }', $depth);
        $ast    = self::parses($source)[0]->ast;
        self::assertNotNull($ast);

        $pad      = static fn(int $level): string => \str_repeat('    ', $level);
        $expected = "<?php\n\n";

        for ($level = 0; $level < $depth; ++$level) {
            $expected .= $pad($level) . "if (\$a) {\n";
        }

        $expected .= $pad($depth) . "f(function () {\n" . $pad($depth + 1) . "g();\n" . $pad($depth) . "});\n";

        for ($level = $depth - 1; $level >= 0; --$level) {
            $expected .= $pad($level) . "}\n";
        }

        self::assertSame($expected, (new PrettyPrinter())->printFile($ast));

        $dump = \explode("\n", (new NodeDumper())->dump($ast, 1));
        self::assertSame(['', 1], [\array_pop($dump), \strspn($dump[0], ' ') / 2]);
        self::assertSame(self::nodes($ast), \count($dump));
        // The program, 400 times an if and its block, then statement, call, closure, block, statement, call and name
        self::assertSame(1 + 1 + 2 * $depth + 6, \max(\array_map(static fn(string $line): int => \strspn($line, ' ') / 2, $dump)));
    }

    /** @return list<Node> */
    private static function statements(ParseResult $result): array
    {
        self::assertInstanceOf(BlockNode::class, $result->ast);

        return $result->ast->statements();
    }

    private static function nodes(Node $node): int
    {
        return 1 + \array_sum(\array_map(self::nodes(...), $node->children()));
    }

    private static function indexed(): ParseConfig
    {
        return new ParseConfig(bind: false, typeCheck: false);
    }

    private static function streamed(): ParseConfig
    {
        return new ParseConfig(bind: false, typeCheck: false, limits: new ResourceLimits());
    }

    /** @return array{ParseResult, ParseResult} with the indexed cursor and with the streaming one */
    private static function parses(string $source): array
    {
        $parser = new PhpParser();

        return [$parser->parse($source, self::indexed()), $parser->parse($source, self::streamed())];
    }

    /**
     * One process lints every source; an error ends only the file it is in.
     *
     * @param list<string> $sources
     * @return array<string, bool>
     */
    private static function lint(array $sources): array
    {
        $dir = \sys_get_temp_dir() . '/parser-statements-' . \bin2hex(\random_bytes(6));
        self::assertTrue(\mkdir($dir));
        $paths = \array_map(static fn(int $i): string => "{$dir}/{$i}.php", \array_keys($sources));

        try {
            foreach ($sources as $i => $source) {
                self::assertSame(\strlen($source), \file_put_contents($paths[$i], $source));
            }

            $output = [];
            \exec(\escapeshellarg(PHP_BINARY) . ' -n -l ' . \implode(' ', \array_map(\escapeshellarg(...), $paths)) . ' 2>&1', $output);
            $clean = \implode("\n", $output) . "\n";

            return \array_combine($sources, \array_map(static fn(string $path): bool => \str_contains($clean, "No syntax errors detected in {$path}\n"), $paths));
        } finally {
            \array_map(\unlink(...), $paths);
            \rmdir($dir);
        }
    }
}
