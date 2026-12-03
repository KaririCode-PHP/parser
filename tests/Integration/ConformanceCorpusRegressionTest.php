<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Visitor\PrettyPrinter;
use PhpParser\Error as OracleError;
use PhpParser\NodeDumper as OracleDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// ── Sources the conformance corpus found rejected ────────────────────
//
// tools/quality/conformance.php compiles php-src's tests and real packages
// with Zend and parses them with the parser. Each source here is valid PHP
// the parser rejected, cut down from the case named: it must now parse
// without an error and reprint to what it meant, judged by nikic's tree.

final class ConformanceCorpusRegressionTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function accepted(): array
    {
        return [
            'quotes in an interpolation (laravel PostgresConnection)' => ['<?php $s = "x {$a["k"]} y \"{$a["k"]}\"";'],
            'interpolation in an interpolated key'                    => ['<?php echo "{$d["a{$x["y"]}"]} $z";'],
            'comments in an interpolation'                            => ["<?php echo \"{\$a /* } \" */ # }\n} end\";"],
            'string in a dollar brace (exception_in_nested_rope)'     => ['<?php $s = "$a${"y$a$a"}y";'],
            'quotes in a backtick interpolation'                      => ['<?php $s = `ls {$a["k"]}`;'],
            'variable-variable static property (assign_coalesce_001)' => ['<?php Test::$$foo ??= $bar; A::$$$c = 1;'],
            'static call named by ${} (expect_015)'                   => ['<?php $x = A::${$a . "_1"}();'],
            'static property named by ${} (bug53347)'                 => ['<?php class C { static function f($t, $k) { return isset(self::${$t}[$k]); } }'],
            'variable-variable members (variable_variables_function_names)' => ['<?php var_dump($$b()->$$b()->$b()); $o?->$$p; $o->${"m"}();'],
            'yield before a binary operator (yield_unary_precedence)' => ['<?php function g() { var_dump(yield * -1); var_dump(yield +1); $a = yield ?? 1; $b = yield instanceof A; }'],
            'exit as a first-class callable (exit_as_function)'       => ['<?php $f = exit(...); $g = die(...); exit(1);'],
            'default with a trailing comma (match/041)'               => ['<?php echo match (1) { 1, 2, => 3, default, => 4 };'],
            'separator apart from a group prefix (ns_093)'            => ['<?php use Foo\Bar  \{ A, B };'],
            'reserved-looking function names (is_callable_basic1)'    => ['<?php function NULL() {} function true() {} function FALSE() {} function self() {} function parent() {}'],
            'append returned by reference (ArrayAccess_indirect_append)' => ['<?php class A { public function &offsetGet($n): mixed { return $this->data[]; } } $f = fn&() => $a[]; $g = function &() { return $b[]; }; function &g() { yield $c[]; }'],
            'data after __halt_compiler (halt01)'                     => ["<?php\nprint \"yo!\\n\";\n__HALT_COMPILER();\nnone of this <?php is code\n?>\n"],
            'binary data after __halt_compiler (gh14603)'             => ["<?php\nnamespace N;\n__halt_compiler() ?>\r\nPK\x03\x04\x00\x14 <? \xff"],
            'heredoc label in an interpolation (flexible-heredoc-complex-test4)' => ["<?php\n\$b = <<<FOO\n    Test\n    \${\n        FOO\n    }\n    FOO;\n"],
            'same heredoc label nested (flexible-heredoc-complex-test2)' => ["<?php\nvar_dump(<<<DOC1\n    a\n    \${<<<DOC1\n        b\n        \${<<<DOC1\n            a\n            DOC1}\n         d\n        DOC1\n    }\n    c\n    DOC1);\n"],
            'binary string prefix (array_combine_variation6, heredoc_002)' => ["<?php \$a = [b\"hello\", b'w', B\"x \$y {\$z}\", b<<<EOT\nh \$y\nEOT, b<<<'EOT'\nn\nEOT];"],
        ];
    }

    /**
     * Valid PHP from the version given: the targets before it report the
     * feature, the others compile it.
     *
     * @return array<string, array{string, PhpVersion}>
     */
    public static function acceptedSince(): array
    {
        return [
            'attributes on a constant (attributes/constants)' => ['<?php #[A(1), B] #[C] const X = 1;', PhpVersion::Php85],
            'partial application of clone (partial_application/clone)' => ['<?php $c = clone(?); $d = clone($o, ?);', PhpVersion::Php86],
            'write through a pipe result (pipe_operator/gh22490)' => ['<?php var_dump((1 |> f(...))->p ??= 99); (1 |> g(...))[0] = 1;', PhpVersion::Php86],
        ];
    }

    #[DataProvider('acceptedSince')]
    public function testZendCompilesItFromItsVersionAndSoDoesTheParser(string $source, PhpVersion $since): void
    {
        $parser = new PhpParser();
        $first  = \array_search($since, PhpVersion::cases(), true);

        foreach (PhpVersion::cases() as $index => $target) {
            $errors = \array_map(static fn($d): string => $d->message, $parser->parse($source, new ParseConfig(targetVersion: $target, bind: false, typeCheck: false))->diagnostics->errors());

            if ($index < $first) {
                self::assertNotSame([], $errors, $target->name);
            } else {
                self::assertSame([], $errors, $target->name);
            }
        }

        $tree   = $parser->parse($source, new ParseConfig(targetVersion: $since, bind: false, typeCheck: false))->ast;
        self::assertNotNull($tree);
        $oracle = (new ParserFactory())->createForNewestSupportedVersion();
        $dumper = new OracleDumper(['dumpComments' => false, 'dumpPositions' => false]);
        $print  = (new PrettyPrinter())->printFile($tree);

        try {
            $expected = $dumper->dump($oracle->parse($source) ?? []);
        } catch (OracleError) {
            // A nikic/php-parser older than the syntax (lowest dependencies):
            // the parser's own round trip stands in for the oracle.
            $again = $parser->parse($print, new ParseConfig(targetVersion: $since, bind: false, typeCheck: false))->ast;
            self::assertNotNull($again);
            self::assertSame($print, (new PrettyPrinter())->printFile($again));

            return;
        }

        self::assertSame($expected, $dumper->dump($oracle->parse($print) ?? []), $print);
    }

    #[DataProvider('accepted')]
    public function testZendCompilesItAndSoDoesTheParser(string $source): void
    {
        $parser = new PhpParser();

        foreach (PhpVersion::cases() as $target) {
            $result = $parser->parse($source, new ParseConfig(targetVersion: $target, bind: false, typeCheck: false));
            self::assertSame([], \array_map(static fn($d): string => $d->message, $result->diagnostics->errors()), $target->name);
        }

        $tree = $parser->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($tree);
        $oracle = (new ParserFactory())->createForNewestSupportedVersion();
        $dumper = new OracleDumper(['dumpComments' => false, 'dumpPositions' => false]);
        $print  = (new PrettyPrinter())->printFile($tree);

        self::assertSame($dumper->dump($oracle->parse($source) ?? []), $dumper->dump($oracle->parse($print) ?? []), $print);
    }

    /** @return array<string, array{string, string}> */
    public static function rejected(): array
    {
        return [
            'append returned by value'           => ['<?php function f() { return $a[]; }', 'Cannot use [] for reading'],
            'append in a by-value arrow'         => ['<?php $f = fn() => $a[];', 'Cannot use [] for reading'],
            'append yielded by value'            => ['<?php function g() { yield $a[]; }', 'Cannot use [] for reading'],
            'append in a closure of a by-ref function' => ['<?php function &f() { $g = function () { return $a[]; }; }', 'Cannot use [] for reading'],
            'unterminated string in an interpolation' => ['<?php $s = "{$a["k}";', 'Unterminated string literal'],
            'separator after a group separator'  => ['<?php use A\ \{B};', "Expected Semicolon, got '\\'"],
            'constant in a function (oss_fuzz_416302790)' => ['<?php function x() { #[Attr] const X = 1; }', "A 'const' declaration is only allowed at the top level"],
            'import in a block'                  => ['<?php if (1) { use A; }', "A 'use' import is only allowed at the top level"],
            'namespace in a function'            => ['<?php function h() { namespace A; }', 'A namespace declaration is only allowed at the top level'],
            'namespace in a namespace'           => ['<?php namespace A { namespace B; }', 'Namespace declarations cannot be nested'],
            '__halt_compiler in a function (halt03)' => ['<?php function g() { __halt_compiler(); }', '__HALT_COMPILER() can only be used from the outermost scope'],
        ];
    }

    #[DataProvider('rejected')]
    public function testZendRejectsItAndSoDoesTheParser(string $source, string $message): void
    {
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));

        self::assertSame($message, $result->diagnostics->errors()[0]->message ?? null);
    }
}
