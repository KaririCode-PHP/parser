<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PhpParser\Error as OracleError;
use PhpParser\NodeDumper as OracleDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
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
            // Zend does not compile what a constant side of && or || decides.
            'operand decided by 0 (expect_015)'                       => ['<?php assert(0 && ($a = function (int|float $c) use ($c) {}));'],
            'operands decided by falsy literals'                      => ['<?php $x = (null and isset(1 + 1)); $z = (0.0 and (unset) $y); $w = \\false && function ($c) use ($c) {};'],
            'operands decided by folded constants'                    => ['<?php $x = !1 && f() = 1; $y = -0 && function ($this) {}; $z = 0 && 1 && function ($c) use ($c) {}; $u = 1 && 0 || 1 || function ($c) use ($c) {};'],
            'operand decided by true'                                 => ['<?php $x = true || (1 ? 2 : 3 ? 4 : 5);'],
            'writes in decided operands'                              => ['<?php $x = 0 && [&f()]; $y = 0 && $a[]; $z = 0 && function () { list() = $a; };'],
            'append in a decided argument'                            => ['<?php $x = f(0 && $b[]);'],
            'append a call takes in a decided element'                => ['<?php $x = [0 && f($b[])];'],
            'append in a decided operand after an array literal'     => ['<?php $x = [1]; $y = 0 && $b[];'],
            'binary nowdocs take no escape'                          => ["<?php \$a = b<<<'X'\n\\u{zz}\nX;\n\$b = B<<<'Y'\n\\u{zz}\nY;"],
            'blank lines of a CRLF heredoc'                          => ["<?php \$a = <<<X\r\n  a\r\n\r\n  b\r\n  X;\r\n"],
            'a namespace named namespaces'                           => ['<?php namespace namespaces\\A;'],
            'attributed closures as operands'                        => ['<?php #[A] function () {} + 1; #[B] static function () {} . "x"; $x = #[C] fn() => 1; f(#[D] static fn() => 2); #[E] fn() => 3;'],
            'first-class callables in decided operands'              => ['<?php $x = 0 && new A(...); $y = 0 && #[A(...)] fn() => 1;'],
            // What the parse errors below leave valid.
            'reserved words as class constants (regression_005)'      => ['<?php class Obj { const return = 1; const die = 2; } const enum = 1; const get = 2;'],
            'new with the fetches Zend takes'                          => ['<?php echo new A::$prop, new A()->prop, (new A)->prop, new $a->b, new $a[\'x\'], new $a::$b, new class {}->x; $y = new namespace\\A;'],
            'numbers with leading zeros'                               => ['<?php $a = [07, 08.5, 08e1, 0x8, 0b1, 0o7, 0, 00];'],
            'offsets of interpolated variables'                        => ['<?php echo "$a[k] $a[0] $a[-1] $a[$b] $a[0x1F]";'],
            'unicode escapes Zend takes (unicode_escape_legacy)'       => ["<?php \$s = [\"\\u{1F602}\", \"\\u202e\", \"\\u\", \"\\u{D801}\", \"\\\\u{zz}\", \"\\u{\$a}\", '\\u{zz}', <<<'N'\n\\u{zz}\nN];"],
            'heredoc indentation Zend takes'                           => ["<?php \$a = <<<X\n  a\n\n   b\n  X;\n\$b = <<<'Y'\n\t\tc\n\t\tY;\n\$c = <<<Z\n  {\$a[\n0]}\n  Z;\n\$d = <<<W\n W;"],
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
    #[Test]
    public function zendCompilesItFromItsVersionAndSoDoesTheParser(string $source, PhpVersion $since): void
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
    #[Test]
    public function zendCompilesItAndSoDoesTheParser(string $source): void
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
            'namespace in a namespace'           => ['<?php namespace A { namespace B; }', 'Cannot mix bracketed namespace declarations with unbracketed namespace declarations'],
            'braced namespace in a namespace'    => ['<?php namespace A { namespace B {} }', 'Namespace declarations cannot be nested'],
            '__halt_compiler in a function (halt03)' => ['<?php function g() { __halt_compiler(); }', '__HALT_COMPILER() can only be used from the outermost scope'],
            // An operand no constant decides is compiled; syntax errors come out in any.
            'operand after a constant that decides nothing' => ['<?php $x = 1 && function ($c) use ($c) {};', 'Cannot use lexical variable $c as a parameter name'],
            'operand after a constant `and` does not take'  => ['<?php $x = null and isset(1 + 1);', 'Cannot use isset() on the result of an expression (you can use "null !== expression" instead)'],
            'operand after a string with an escape'         => ['<?php $x = "0\\x" && function ($c) use ($c) {};', 'Cannot use lexical variable $c as a parameter name'],
            'operand of && inside xor'                      => ['<?php $x = true xor true && function ($c) use ($c) {};', 'Cannot use lexical variable $c as a parameter name'],
            'list() alone in a decided operand'             => ['<?php $x = 0 && list($a);', 'Cannot use list() as standalone expression'],
            'stray reference in a decided operand'          => ['<?php $x = 0 && function () { $x = 1 + &$y; };', "Unexpected '&' (Ampersand) in expression"],
            'syntax error in a decided operand'             => ['<?php $x = 0 && (1 +);', "Expected expression, got ')' (RightParen)"],
            // Zend evaluates an array literal's elements as constants first: that visits the decided side.
            'append in a decided element'                   => ['<?php $x = [0 && $b[]];', 'Cannot use [] for reading'],
            'append under a sign in a decided element'      => ['<?php $x = [$y, 0 && -$b[]];', 'Cannot use [] for reading'],
            'append in a decided element after an array'    => ['<?php $x = [[1], 0 && $b[]];', 'Cannot use [] for reading'],
            'append in a nested decided element'            => ['<?php $x = [0 && (0 && $b[])];', 'Cannot use [] for reading'],
            // Zend's parse errors, from its scanner and its grammar.
            'die as a constant name (define_die_constant)'   => ['<?php const die = 5;', "Expected identifier, got 'die'"],
            'return as a constant name (regression_005)'     => ['<?php const return = 1;', "Expected identifier, got 'return'"],
            'empty group use (ns_trailing_comma_error_01)'   => ['<?php use Baz\\{};', "Expected name in group use, got '}'"],
            'type in a typed group use (ns_094)'             => ['<?php use const Foo\\Bar\\{A, const B};', "Expected name in group use, got 'const'"],
            'qualified name in a group use (ns_096)'         => ['<?php use Foo\\Bar\\{\\Baz};', "Expected name in group use, got '\\Baz'"],
            'relative namespace name (namespace_name_namespace_start)' => ['<?php namespace NAMEspace\\xyz;', "Expected namespace name, got 'NAMEspace\\xyz'"],
            'new namespace (bug43343)'                       => ['<?php namespace Foo; var_dump(new namespace::$foo);', "Expected class name, got 'namespace' (KwNamespace)"],
            'new readonly without class'                     => ['<?php $o = new readonly;', "Expected class name, got 'readonly' (KwReadonly)"],
            'first-class callable of a new'                  => ['<?php $o = new A(...);', 'Cannot create Closure for new expression'],
            'first-class callable of an anonymous class'     => ['<?php $o = new class(...) {};', 'Cannot create Closure for new expression'],
            'first-class callable as an attribute argument'  => ['<?php function g(#[A(...)] $p) {}', 'Cannot create Closure as attribute argument'],
            'property of a new without arguments (new_without_ctor_arguments_parentheses_property)' => ['<?php echo new A->prop;', "Unexpected '->' after new without arguments"],
            'offset of a new without arguments (new_without_ctor_arguments_parentheses_array_access)' => ['<?php echo new A[\'test\'];', "Unexpected '[' after new without arguments"],
            'constant of a new without arguments (new_without_ctor_arguments_parentheses_constant)' => ['<?php echo new A::C;', "Unexpected '::' after new without arguments"],
            'method of new static without arguments'        => ['<?php echo new static->x;', "Unexpected '->' after new without arguments"],
            'static property type (static_type_property)'   => ['<?php class T { public ?static $foo; }', "Unexpected 'static' in a property type"],
            'octal literal with an 8 (invalid_octal)'       => ['<?php $x = 08;', 'Invalid numeric literal'],
            'octal literal with a separator and a 9'        => ['<?php $x = 0_9;', 'Invalid numeric literal'],
            'empty unicode escape (unicode_escape_empty)'   => ['<?php var_dump("\\u{}");', 'Invalid UTF-8 codepoint escape sequence'],
            'unicode escape with a blank (unicode_escape_whitespace)' => ["<?php \$s = <<<X\n\\u{1F602 }\nX;", 'Invalid UTF-8 codepoint escape sequence'],
            'unicode escape too large (unicode_escape_large_codepoint)' => ['<?php $s = "\\u{110000} $a";', 'Invalid UTF-8 codepoint escape sequence: Codepoint too large'],
            'quoted offset in an interpolation (bug21820)'  => ['<?php echo "$arr[\'foo\']";', 'Expected a name, a number or a variable as the offset of an interpolated variable'],
            'heredoc line short of the indentation (flexible-heredoc-error4)' => ["<?php echo <<<END\n      a\n     b\n    c\n     END;", 'Invalid body indentation level (expecting an indentation level of at least 5)'],
            'heredoc variable short of the indentation (bug76439_2)' => ["<?php \$foo = 1; var_dump(<<<BAR\n \$foo\n\$foo\n BAR);", 'Invalid body indentation level (expecting an indentation level of at least 1)'],
            'tab in a space indentation (flexible-heredoc-error12)' => ["<?php echo <<<END\n a\n\tb\n END;", 'Invalid indentation - tabs and spaces cannot be mixed'],
            'mixed closing indentation (flexible-nowdoc-error5)' => ["<?php echo <<<'END'\n\t END;", 'Invalid indentation - tabs and spaces cannot be mixed'],
            'binary heredoc short of the indentation'       => ["<?php echo b<<<X\n  a\n b\n  X;", 'Invalid body indentation level (expecting an indentation level of at least 2)'],
            'BINARY heredoc short of the indentation'       => ["<?php echo B<<<X\n  a\n b\n  X;", 'Invalid body indentation level (expecting an indentation level of at least 2)'],
            'heredoc line after a multi-line interpolation' => ["<?php \$c = <<<Z\n  {\$a[\n0]}\n b\n  Z;", 'Invalid body indentation level (expecting an indentation level of at least 2)'],
            'unicode escape in a heredoc with a quote'      => ["<?php echo <<<X\nit's \\u{}\nX;", 'Invalid UTF-8 codepoint escape sequence'],
            'unicode escape in a string with a quote'       => ['<?php echo "it\'s \\u{}";', 'Invalid UTF-8 codepoint escape sequence'],
            'unicode escape in a binary string with a quote' => ['<?php echo b"\'\\u{}";', 'Invalid UTF-8 codepoint escape sequence'],
            'unicode escape after <<< in a string'          => ['<?php echo "<<<\'\\u{}";', 'Invalid UTF-8 codepoint escape sequence'],
            'unicode escape after another escape'           => ['<?php echo "a\\n\\u{}";', 'Invalid UTF-8 codepoint escape sequence'],
            'unicode escape after a valid one'              => ['<?php echo "\\u{41}\\u{}";', 'Invalid UTF-8 codepoint escape sequence'],
            'STATIC in a property type'                     => ['<?php class T { public ?STATIC $foo; }', "Unexpected 'static' in a property type"],
            'nowdoc with a dollar short of the indentation' => ["<?php echo <<<'X'\n  \$a\n b\n  X;", 'Invalid body indentation level (expecting an indentation level of at least 2)'],
            'unicode escape in an interpolated heredoc'     => ["<?php echo <<<X\n\$a \\u{}\nX;", 'Invalid UTF-8 codepoint escape sequence'],
        ];
    }

    /** nikic/php-parser reports an empty array element while it parses; Zend never compiles this one. */
    #[Test]
    public function anEmptyArrayElementInADecidedOperandIsNoError(): void
    {
        $result = (new PhpParser())->parse("<?php \$y = '' && [1, , 2];", new ParseConfig(bind: false, typeCheck: false));

        self::assertSame([], $result->diagnostics->errors());
    }

    #[Test]
    public function whatFollowsADecidedOperandIsCheckedAsUsual(): void
    {
        $result = (new PhpParser())->parse('<?php $x = 0 && $a[]; $y = (unset) $z; function f(int $a = null) {}', new ParseConfig(bind: false, typeCheck: false));
        $all    = array_map(static fn($diagnostic): string => $diagnostic->message, $result->diagnostics->all());

        self::assertSame(['The (unset) cast is no longer supported'], array_map(static fn($error): string => $error->message, $result->diagnostics->errors()));
        self::assertContains('Implicitly marking parameter $a as nullable is deprecated, the explicit nullable type must be used instead', $all);
    }

    /** Zend stops at the first error; the parser reports the item and the brace it still expects. */
    #[Test]
    public function aGroupUseItemThatIsNoNameEndsTheGroup(): void
    {
        $result = (new PhpParser())->parse('<?php use Foo\Bar\{\Baz};', new ParseConfig(bind: false, typeCheck: false));

        self::assertSame(["Expected name in group use, got '\\Baz'", "Expected 'RightBrace', got 'FullyQualifiedName'"], array_map(static fn($error): string => $error->message, $result->diagnostics->errors()));
    }

    #[Test]
    public function anOffsetThatIsNoNameNumberOrVariableIsReportedAtItsBracket(): void
    {
        $source = '<?php echo "$arr[\'foo\']";';
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        $error  = $result->diagnostics->errors()[0] ?? null;

        self::assertNotNull($error);
        self::assertSame([16, 17], [$error->span->start->offset, $error->span->end->offset], 'the bracket after $arr');
    }

    #[DataProvider('rejected')]
    #[Test]
    public function zendRejectsItAndSoDoesTheParser(string $source, string $message): void
    {
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));

        self::assertSame($message, $result->diagnostics->errors()[0]->message ?? null);
    }
}
