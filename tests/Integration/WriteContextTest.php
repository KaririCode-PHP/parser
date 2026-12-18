<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Tests\CaseBatches;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Write contexts (ADR-016) ─────────────────────────────────────────
//
// Every target version accepts the writes Zend compiles for it and
// rejects the rest: the shared fixtures record Zend 8.4, 8.5 and 8.6. The
// installed Zend 8.4 or 8.5 lints the whole set again; Zend 8.6 runs
// tools/quality/php86-conformance.php. Only fixed snippets are linted,
// never executed.

final class WriteContextTest extends TestCase
{
    /** @return array<string, array{string, bool, bool, bool}> source; whether Zend 8.4, 8.5 and 8.6 compile it */
    public static function cases(): array
    {
        /** @var array<string, array{string, bool, bool, bool}> */
        return require __DIR__ . '/../Fixture/write-context-cases.php';
    }

    /** @return array<string, array{array<string, array{string, bool, bool, bool}>}> sixteen cases a data set (CaseBatches) */
    public static function batches(): array
    {
        return CaseBatches::of(self::cases(), 16);
    }

    /** @param array<string, array{string, bool, bool, bool}> $cases */
    #[DataProvider('batches')]
    #[Test]
    public function eachTargetVersionAcceptsTheWritesZendCompiles(array $cases): void
    {
        $wrong = [];

        foreach ($cases as $id => [$body, $php84, $php85, $php86]) {
            $parser   = new PhpParser();
            $source   = self::source($body);
            $verdicts = [];

            // Whether it compiles; the errors when they reject what Zend compiles.
            foreach ([[PhpVersion::Php84, $php84], [PhpVersion::Php85, $php85], [PhpVersion::Php86, $php86]] as [$version, $expected]) {
                $errors = \array_map(static fn($d): string => $d->message, $parser->parse($source, new ParseConfig(targetVersion: $version, bind: false, typeCheck: false))->diagnostics->errors());

                $verdicts[$version->name] = [$expected, $errors === [] ? true : ($expected ? $errors : false)];
            }

            $streamed = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php86, limits: new ResourceLimits(), bind: false, typeCheck: false));

            $verdicts['streamed route'] = [$php86, !$streamed->hasErrors()];
            $wrong += CaseBatches::mismatches($id, $body, $verdicts);
        }

        self::assertSame([], $wrong);
    }

    #[Test]
    public function theInstalledZendCompilesWhatTheFixturesRecord(): void
    {
        if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80600) {
            self::markTestSkipped('Zend 8.4 and 8.5 lint here; tools/quality/php86-conformance.php lints Zend 8.6.');
        }

        $column = PHP_VERSION_ID >= 80500 ? 2 : 1;
        $dir    = \sys_get_temp_dir() . '/parser-write-context-' . \bin2hex(\random_bytes(6));
        self::assertTrue(\mkdir($dir));
        $paths = [];

        try {
            foreach (self::cases() as $id => $case) {
                $path = $dir . '/' . \count($paths) . '.php';
                $source = self::source($case[0]);
                self::assertSame(\strlen($source), \file_put_contents($path, $source));
                $paths[$path] = [$id, $case[$column]];
            }

            // One process lints every file; a compile error ends only its own file.
            $output = [];
            \exec(\escapeshellarg(PHP_BINARY) . ' -n -l ' . \implode(' ', \array_map(\escapeshellarg(...), \array_keys($paths))) . ' 2>&1', $output);
            $clean = \implode("\n", $output);

            foreach ($paths as $path => [$id, $expected]) {
                self::assertSame($expected, \str_contains($clean, 'No syntax errors detected in ' . $path), $id);
            }
        } finally {
            \array_map(\unlink(...), \array_keys($paths));
            \rmdir($dir);
        }
    }

    /** @return array<string, array{string, PhpVersion, list<array{int, string}>}> source; target; code and message of each error */
    public static function diagnostics(): array
    {
        return [
            'object held in a constant before PHP 8.6' => ['C->p = 1;', PhpVersion::Php85, [[DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE, 'Writing a property of an object held in a constant requires PHP 8.6']]],
            'object held in a constant on PHP 8.6' => ['C->p = 1;', PhpVersion::Php86, []],
            'object held in a constant, incremented, before PHP 8.6' => ['C->p++;', PhpVersion::Php85, [[DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE, 'Writing a property of an object held in a constant requires PHP 8.6']]],
            'result of an assignment before PHP 8.6' => ['($v = $w)[0] = 1;', PhpVersion::Php84, [[DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE, 'Writing through the result of an assignment requires PHP 8.6']]],
            'dimension of a constant' => ['C[0] = 1;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use temporary expression in write context']]],
            'clone' => ['(clone $o)->p = 1;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use result of built-in function in write context']]],
            'function call' => ['f() .= 1;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, "Can't use function return value in write context"]]],
            'method call' => ['unset($o->m());', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, "Can't use method return value in write context"]]],
            'nullsafe method call' => ['$o?->m() = 1;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, "Can't use method return value in write context"]]],
            'nullsafe' => ['$o?->p++;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, "Can't use nullsafe operator in write context"]]],
            'nullsafe call under a property' => ['$o?->m()->p = 1;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, "Can't use nullsafe operator in write context"]]],
            'static property of a nullsafe class' => ['$o?->b::$c = 1;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, "Can't use nullsafe operator in write context"]]],
            'nullsafe reference' => ['$y = &$o?->p;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot take reference of a nullsafe chain']]],
            '$GLOBALS reference' => ['$y = &$GLOBALS;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot acquire reference to $GLOBALS']]],
            '$GLOBALS' => ['$GLOBALS = [];', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, '$GLOBALS can only be modified using the $GLOBALS[$name] = $value syntax']]],
            'rebinding $this' => ['class C { function m() { $this ??= 1; } }', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot re-assign $this']]],
            'unsetting $this' => ['class C { function m() { unset($this); } }', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot unset $this']]],
            'appending in ??=' => ['$v[] ??= 1;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use [] for reading']]],
            'unsetting an append' => ['unset($v[]);', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use [] for unsetting']]],
            'reading an append' => ['$y = $v[] + 1;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use [] for reading']]],
            'temporary in a list' => ['["s"] = $a;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Assignments can only happen to writable values']]],
            'nullsafe property in a list' => ['[$o?->p] = $a;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Assignments can only happen to writable values']]],
            'nullsafe call in a list' => ['[$o?->m()] = $a;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Assignments can only happen to writable values']]],
            'reference out of place' => ['f(&$x);', PhpVersion::Php86, [[DiagnosticCode::UNEXPECTED_TOKEN, "Unexpected '&' (Ampersand) in expression"]]],
            'reference to a constant' => ['$y = &C;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot take a reference to this expression']]],
            'increment of a constant' => ['C++;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot increment or decrement this expression']]],
            'unset of a constant' => ['unset(C);', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot unset this expression']]],
            'foreach of a constant' => ['foreach ($a as C) {}', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot assign to this expression']]],
            'compound to a list' => ['[$a] .= 1;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot assign to this expression']]],
            'reference key' => ['foreach ($a as &$k => $v) {}', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Key element cannot be a reference']]],
            'list key' => ['foreach ($a as [$k] => $v) {}', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use list as key element']]],
            'empty list' => ['[,] = $a;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use empty list']]],
            'spread in a list' => ['[$x, ...$a] = $b;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Spread operator is not supported in assignments']]],
            'keyed and unkeyed' => ['["k" => $b, $a] = $c;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot mix keyed and unkeyed array entries in assignments']]],
            'hole in a keyed list' => ['["k" => $b, , ] = $d;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use empty array entries in keyed array assignment']]],
            'list() inside []' => ['[[$a], list($b)] = $c;', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot mix [] and list()']]],
            'list() as a value' => ['$y = [list($a)];', PhpVersion::Php86, [[DiagnosticCode::UNEXPECTED_TOKEN, 'Cannot use list() as standalone expression']]],
            'isset of a call' => ['isset(f());', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use isset() on the result of an expression (you can use "null !== expression" instead)']]],
            'use $this' => ['$f = function () use ($this) {};', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use $this as lexical variable']]],
            'use an auto-global' => ['$f = function () use (&$_SESSION) {};', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use auto-global as lexical variable']]],
            'use twice' => ['$f = function () use ($x, &$x) {};', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use variable $x twice']]],
            'use a parameter' => ['$f = function ($x) use ($x) {};', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use lexical variable $x as a parameter name']]],
            'global $this' => ['function g() { global $this; }', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use $this as global variable']]],
            'global dimension' => ['function g() { global $a[0]; }', PhpVersion::Php86, [[DiagnosticCode::UNEXPECTED_TOKEN, 'Expected a variable']]],
            'static $this' => ['function g() { static $this; }', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot use $this as static variable']]],
            'static variable variable' => ['function g() { static $$v = 1; }', PhpVersion::Php86, [[DiagnosticCode::UNEXPECTED_TOKEN, 'Expected a variable']]],
            'nullsafe property returned by reference' => ['function &f($a) { return $a?->b; }', PhpVersion::Php85, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot take reference of a nullsafe chain']]],
            'nullsafe call returned by reference' => ['function &f($a) { return $a?->b(); }', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot take reference of a nullsafe chain']]],
            'nullsafe call returned by reference before PHP 8.6' => ['function &f($a) { return $a?->b(); }', PhpVersion::Php85, []],
            'nullsafe property yielded by reference' => ['function &g($a) { yield $a?->b; }', PhpVersion::Php84, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot take reference of a nullsafe chain']]],
            'nullsafe call yielded by reference' => ['function &g($a) { yield $a?->b(); }', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot take reference of a nullsafe chain']]],
            'two nullsafe calls returned by reference' => ['function &f($a) { if ($a) { return $a?->b(); } return $a?->c(); }', PhpVersion::Php86, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot take reference of a nullsafe chain'], [DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot take reference of a nullsafe chain']]],
            // A hook's body is a function of its own: by reference as `&get`, a short get hook returning its body.
            'nullsafe property a by-reference get hook returns' => ['class A { public $x { &get { return $this?->y; } } }', PhpVersion::Php84, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot take reference of a nullsafe chain']]],
            'nullsafe property a short by-reference get hook returns' => ['class A { public $x { &get => $this?->y; } }', PhpVersion::Php84, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot take reference of a nullsafe chain']]],
            'nullsafe property a get hook returns in a by-reference function' => ['function &f() { class A { public $x { get { return $this?->y; } } } }', PhpVersion::Php84, []],
            'nullsafe property a short get hook returns in a by-reference function' => ['function &f() { class A { public $x { get => $this?->y; } } }', PhpVersion::Php84, []],
            'nullsafe property a by-reference generator hook yields' => ['class A { public $x { &get { yield 1; return $this?->y; } } }', PhpVersion::Php84, []],
            'a yield in a hook makes no generator of the function around it' => ['function &f($a) { class A { public $x { get { yield 1; } } } return $a?->b; }', PhpVersion::Php84, [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, 'Cannot take reference of a nullsafe chain']]],
        ];
    }

    #[Test]
    public function theParserFlagsEachFunctionItsBodyMakesAGenerator(): void
    {
        $source = '<?php function f() { yield; } function g() { $c = function () { yield; }; $a = fn() => yield; }'
            . ' abstract class A { function m() { yield; } function n() {} abstract function o(); public $x { get { yield; } set {} } }';
        $ast = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);
        $flags = [];
        $walk = static function (Node $node) use (&$walk, &$flags): void {
            if ($node instanceof Decl\FunctionNode || $node instanceof Decl\MethodNode || $node instanceof Expr\ClosureNode || $node instanceof Expr\ArrowFunctionNode || $node instanceof Decl\PropertyHookNode) {
                $flags[] = $node->attribute('generator');
            }
            foreach ($node->children() as $child) {
                $walk($child);
            }
        };
        $walk($ast);

        // In source order: f, g (whose closure and arrow function yield, not g), A::m, A::n, A::o, the get hook, the set hook.
        self::assertSame([true, null, true, true, true, null, null, true, null], $flags);
    }

    /** @param list<array{int, string}> $expected */
    #[DataProvider('diagnostics')]
    #[Test]
    public function aWriteReportsWhatPhpReports(string $body, PhpVersion $target, array $expected): void
    {
        $result = (new PhpParser())->parse('<?php ' . $body, new ParseConfig(targetVersion: $target, bind: false, typeCheck: false));

        self::assertSame($expected, \array_map(static fn($d): array => [$d->code, $d->message], $result->diagnostics->errors()));
    }

    #[Test]
    public function aProblemOfAListEntrySpansTheEntryOrElseTheList(): void
    {
        $parser = new PhpParser();
        $spread = $parser->parse('<?php [...$a] = $b;')->diagnostics->errors();
        $hole   = $parser->parse('<?php ["k" => $b, , ] = $d;')->diagnostics->errors();

        self::assertCount(1, $spread);
        self::assertSame([7, 12], [$spread[0]->span->start->offset, $spread[0]->span->end->offset], 'the spread entry');
        self::assertCount(1, $hole);
        self::assertSame(6, $hole[0]->span->start->offset, 'a hole has no span: the list');
    }

    #[Test]
    public function theWritesOnlyPhp86AcceptsRideOnTheTree(): void
    {
        $parser = new PhpParser();
        $tree   = $parser->parse('<?php C->p = 1; $x = 1;', new ParseConfig(targetVersion: PhpVersion::Php86))->ast;
        self::assertNotNull($tree);

        /** @var list<array{string, Span}> $writes */
        $writes = $tree->attribute('php86Writes');
        self::assertCount(1, $writes);
        self::assertSame('Writing a property of an object held in a constant', $writes[0][0]);
        self::assertSame(6, $writes[0][1]->start->offset);
        self::assertNull($parser->parse('<?php $x = 1;')->ast?->attribute('php86Writes'), 'a parse starts with none');
    }

    #[Test]
    public function theErrorsOnlyPhp86ReportsRideOnTheTree(): void
    {
        $parser = new PhpParser();
        $source = '<?php function &f($a) { return $a?->b(); }';

        foreach ([1, 2] as $parse) {
            // The second parse reads the tree the first one cached.
            $result = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php86, optimize: true));
            $errors = $result->diagnostics->errors();

            self::assertCount(1, $errors, "parse {$parse}");
            self::assertSame([31, 39], [$errors[0]->span->start->offset, $errors[0]->span->end->offset], 'the call');
            self::assertSame([], $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php85, optimize: true))->diagnostics->errors(), 'PHP 8.5 takes it');
        }

        self::assertNull($parser->parse('<?php $x = 1;')->ast?->attribute('php86Rejects'), 'a parse starts with none');
    }

    #[Test]
    public function anErrorOnlyPhp86ReportsIsNoCascadeOfAParseError(): void
    {
        $errors = (new PhpParser())->parse('<?php function &f($a) { return $a?->b(); } $x = ;', new ParseConfig(targetVersion: PhpVersion::Php86, bind: false, typeCheck: false))->diagnostics->errors();

        self::assertSame(["Expected expression, got ';' (Semicolon)", 'Cannot take reference of a nullsafe chain'], \array_map(static fn($d): string => $d->message, $errors));
    }

    #[Test]
    public function aParseTheBudgetStopsLeavesNoNotesForTheNextOne(): void
    {
        $parser = new PhpParser();
        $notes  = '<?php function &f($a) { return $a?->b(); } C->p = 1; function &g(): void {} ';
        $deep   = '$x = ' . \str_repeat('(', 64) . '1' . \str_repeat(')', 64) . ';';

        self::assertNull($parser->parse($notes . $deep, new ParseConfig(targetVersion: PhpVersion::Php86, limits: new ResourceLimits(maxRecursionDepth: 32), bind: false, typeCheck: false))->ast, 'the budget stops the parse');

        foreach ([PhpVersion::Php85, PhpVersion::Php86] as $target) {
            self::assertSame([], $parser->parse('<?php $y = 1;', new ParseConfig(targetVersion: $target, bind: false, typeCheck: false))->diagnostics->all(), $target->name);
        }
    }

    #[Test]
    public function eachParseStartsOutsideAnyFunction(): void
    {
        $parser = new PhpParser();

        foreach ([1, 2] as $parse) {
            $errors = $parser->parse('<?php function &f() { static $a = []; return $a; } return $a[];', new ParseConfig(bind: false, typeCheck: false))->diagnostics->errors();

            self::assertSame(['Cannot use [] for reading'], \array_map(static fn($d): string => $d->message, $errors), "parse {$parse}: a script returns by value");
        }
    }

    private static function source(string $body): string
    {
        return \str_contains($body, '$this') && !\str_contains($body, 'function') ? "<?php class Z { function g() { {$body} } }" : '<?php ' . $body;
    }
}
