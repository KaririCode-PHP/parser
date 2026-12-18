<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Class references in constant expressions, which Zend resolves while it
 * compiles (zend_compile_const_expr_class_name(),
 * zend_compile_const_expr_class_const(), zend_ensure_valid_class_fetch_type()),
 * and the operations a constant expression cannot hold. Each source comes
 * with the first error `php -l` of Zend 8.4.28 reports, or null; the
 * installed Zend 8.4 or 8.5 must report the same, and php86-lint-cases.php
 * holds Zend 8.6's verdicts. Where Zend knows no scope (top-level code,
 * closures, traits) self, parent and static are not checked.
 */
final class ConstantExpressionClassReferenceTest extends TestCase
{
    private const string STATIC_CLASS = 'static::class cannot be used for compile-time class name resolution';

    private const string NO_PARENT = 'Cannot use "parent" when current class scope has no parent';

    private const string EXPRESSION_CLASS = '(expression)::class cannot be used in constant expressions';

    private const string ILLEGAL_CLASS = 'Illegal class name';

    private const string STATIC_CONSTANT = '"static::" is not allowed in compile-time constants';

    private const string INVALID = 'Constant expression contains invalid operations';

    /** @return array<string, array{string, ?string}> */
    public static function cases(): array
    {
        $noScope = static fn(string $name): string => "Cannot use \"{$name}\" when no class scope is active";

        return [
            'static::class in a function default'            => ['function f($a = static::class) {}', $noScope('static')],
            'self::class in a function default'              => ['function f($a = self::class) {}', $noScope('self')],
            'parent::class in a function default'            => ['function f($a = parent::class) {}', $noScope('parent')],
            'static::class on a function'                    => ['#[A(static::class)] function f() {}', $noScope('static')],
            'static::class on a function parameter'          => ['function f(#[A(static::class)] $a) {}', $noScope('static')],
            'static::class in a function in a method'        => ['class C { function m() { function f($a = static::class) {} } }', $noScope('static')],
            'static::class in a namespaced function'         => ['namespace A { function f($a = static::class) {} }', $noScope('static')],
            'STATIC::CLASS in a function default'            => ['function f($a = STATIC::CLASS) {}', $noScope('static')],
            'static::class in a new argument of a function'  => ['function f($a = new A(static::class)) {}', $noScope('static')],
            'static::class in a closure default'             => ['$f = function ($a = static::class) {};', self::STATIC_CLASS],
            'static::class in a closure default in a class'  => ['class C { function m() { $f = function ($a = static::class) {}; } }', self::STATIC_CLASS],
            'static::class in an arrow function default'     => ['$f = fn ($a = static::class) => 1;', self::STATIC_CLASS],
            'static::class on a closure'                     => ['$f = #[A(static::class)] function () {};', self::STATIC_CLASS],
            'static::class in a method default'              => ['class C { function f($a = static::class) {} }', self::STATIC_CLASS],
            'static::class in a default after a hook'        => ['class C { public int $p { set(int $v) {} } function f($a = static::class) {} }', self::STATIC_CLASS],
            'parent::class in a method default'              => ['class C { function f($a = parent::class) {} }', self::NO_PARENT],
            'parent::class in a trait method default'        => ['trait T { function f($a = parent::class) {} }', null],
            'static::class in a trait method default'        => ['trait T { function f($a = static::class) {} }', self::STATIC_CLASS],
            'static::class in a class constant'              => ['class C { const X = static::class; }', self::STATIC_CLASS],
            '\\static::class in a class constant'            => ['class C { const X = \\static::class; }', self::STATIC_CLASS],
            'static::class in an array'                      => ['class C { const X = [1, static::class]; }', self::STATIC_CLASS],
            'static::class in a new argument'                => ['class C { function f($a = new A(static::class)) {} }', self::STATIC_CLASS],
            'static::class in an interface constant'         => ['interface I { const X = static::class; }', self::STATIC_CLASS],
            'parent::class in an enum constant'              => ['enum E { const X = parent::class; }', self::NO_PARENT],
            'static::class in a property default'            => ['class C { public $p = static::class; }', self::STATIC_CLASS],
            'static::class in an enum case'                  => ['enum E: string { case A = static::class; }', self::STATIC_CLASS],
            'static::class on a class'                       => ['#[A(static::class)] class C {}', self::STATIC_CLASS],
            'parent::class on a class without a parent'      => ['#[A(parent::class)] class C {}', self::NO_PARENT],
            'static::class on an anonymous class'            => ['$o = new #[A(static::class)] class {};', self::STATIC_CLASS],
            'self::class in a class constant'                => ['class C { const X = self::class; }', null],
            'static::class in a global constant'             => ['const X = static::class;', self::STATIC_CLASS],
            'static::class in a namespaced global constant'  => ['namespace A { const X = static::class; }', self::STATIC_CLASS],
            'self::class in a global constant'               => ['const X = self::class;', null],
            'parent::class in a global constant'             => ['const X = parent::class;', null],
            'an array ::class'                               => ['const A = [0]::class;', self::EXPRESSION_CLASS],
            'a new object ::class'                           => ['function f($a = (new A)::class) {}', self::EXPRESSION_CLASS],
            'a variable ::class'                             => ['class C { const X = $x::class; }', self::EXPRESSION_CLASS],
            'a parenthesized name ::class'                   => ['class C { const X = (C)::class; }', self::EXPRESSION_CLASS],
            'a string ::class'                               => ["class C { const X = 'C'::class; }", null],
            'a parenthesized string ::class'                 => ["const X = ('C')::class;", null],
            'a heredoc ::class'                              => ["const X = (<<<A\nC\nA)::class;", null],
            'strings joined with a dot ::class'              => ["const X = ('A' . 'B')::class;", null],
            'numbers joined with a dot ::class'              => ['const X = (1 . 2.5)::class;', null],
            'true ::class'                                   => ['const X = true::class;', null],
            'false ::class'                                  => ['const X = false::class;', null],
            'null ::class'                                   => ['const X = null::class;', null],
            'an integer ::class'                             => ['const X = (1)::class;', self::ILLEGAL_CLASS],
            'a float ::class'                                => ['const X = (1.5)::class;', self::ILLEGAL_CLASS],
            'a parenthesized true ::class'                   => ['const X = (true)::class;', self::EXPRESSION_CLASS],
            'a parenthesized true ::CLASS'                   => ['const X = (true)::CLASS;', self::EXPRESSION_CLASS],
            'an array ::Class'                               => ['const X = [1]::Class;', self::EXPRESSION_CLASS],
            'a sum ::class'                                  => ['const X = (1 + 2)::class;', self::EXPRESSION_CLASS],
            'a negative number joined after ::class'         => ["const X = ('A' . -1)::class;", self::EXPRESSION_CLASS],
            'a negative number joined before ::class'        => ["const X = (-1 . 'A')::class;", self::EXPRESSION_CLASS],
            'static:: constant in a function default'        => ['function f($a = static::X) {}', self::STATIC_CONSTANT],
            'static:: constant in a class constant'          => ['class C { const X = static::Y; }', self::STATIC_CONSTANT],
            'static:: constant in a new argument'            => ['function f($a = new A(static::X)) {}', self::STATIC_CONSTANT],
            'a string class constant'                        => ["class C { const Y = 1; const X = 'C'::Y; }", null],
            'self:: constant in a function default'          => ['function f($a = self::X) {}', null],
            'a dynamic constant name'                        => ['function f($a = A::{"X"}) {}', null],
            'instanceof in a default'                        => ['function f($a = X instanceof Y) {}', self::INVALID],
            'a backtick string in a default'                 => ['function f($a = `ls`) {}', self::INVALID],
            'a backtick string in a class constant'          => ['class C { const X = `ls`; }', self::INVALID],
            'an interpolated backtick string'                => ['function f($a = `ls $x`) {}', self::INVALID],
        ];
    }

    #[DataProvider('cases')]
    #[Test]
    public function eachTargetReportsWhatZendReports(string $source, ?string $error): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());

        foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $version) {
            $errors = $parser->parse('<?php ' . $source, new ParseConfig(targetVersion: $version))->diagnostics->errors();

            self::assertSame($error, $errors === [] ? null : $errors[0]->message, $version->name);
        }
    }

    #[Test]
    public function theInstalledZendReportsTheSame(): void
    {
        if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80600) {
            self::markTestSkipped('Zend 8.4 and 8.5 lint here; php86-lint-cases.php holds the verdicts of Zend 8.6.');
        }

        $dir = \sys_get_temp_dir() . '/parser-class-reference-' . \bin2hex(\random_bytes(6));
        self::assertTrue(\mkdir($dir));
        $paths = [];

        try {
            foreach (self::cases() as $id => [$source, $error]) {
                $path = $dir . '/' . \count($paths) . '.php';
                self::assertSame(\strlen('<?php ' . $source), \file_put_contents($path, '<?php ' . $source));
                $paths[$path] = [$id, $error];
            }

            $output = [];
            \exec(\escapeshellarg(PHP_BINARY) . ' -n -d error_reporting=-1 -d display_errors=1 -l ' . \implode(' ', \array_map(\escapeshellarg(...), \array_keys($paths))) . ' 2>&1', $output);
            $errors = [];

            foreach ($output as $line) {
                if (\preg_match('/\AFatal error: (.*) in (\S+) on line \d+\z/', $line, $m) === 1) {
                    $errors[$m[2]] ??= $m[1];
                }
            }

            foreach ($paths as $path => [$id, $error]) {
                self::assertSame($error, $errors[$path] ?? null, $id);
            }
        } finally {
            foreach (\array_keys($paths) as $path) {
                \unlink($path);
            }

            \rmdir($dir);
        }
    }
}
