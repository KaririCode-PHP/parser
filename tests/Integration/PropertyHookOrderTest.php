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
 * The first error of a source where Zend could report more than one: it
 * stops at its first. The checks of a property and its hooks run where
 * zend_compile_prop_decl() and zend_compile_property_hooks() make them,
 * among those of the members around them; a hook modifier is an error of
 * the parse, before any of the compiler's; and the linker's errors go
 * where Zend reaches them (CompileTimeLinker). Recorded from `php -n -l`
 * of Zend 8.4.28; Zend 8.5 and 8.6 make these checks alike.
 */
final class PropertyHookOrderTest extends TestCase
{
    /** @return array<string, array{string, string}> source; the first error Zend reports */
    public static function cases(): array
    {
        return [
            'final private hook before a break' => ['class T { private $p { final get; } function f() { break; } }', 'Property hook cannot be both final and private'],
            'a break before a final private hook' => ['class T { function f() { break; } private $p { final get; } }', '\'break\' not in the \'loop\' or \'switch\' context'],
            'hooks on a static property before a break' => ['class T { public static $p { get => 1; } function f() { break; } }', 'Cannot declare hooks for static property'],
            'get by reference beside a set before a break' => ['class T { public $p { &get => $this->p; set => $value; } function f() { break; } }', 'Get hook of backed property T::p with set hook may not return by reference'],
            'asymmetric untyped property before a break' => ['class T { public private(set) $p; function f() { break; } }', 'Property with asymmetric visibility T::$p must have type'],
            'set parameter of an unrelated class before a break' => ['class A {} class B {} class T { public A $p { set(B $v) {} } function f() { break; } }', 'Type of parameter $v of hook T::$p::set must be compatible with property type'],
            'a break before a set parameter of an unrelated class' => ['class A {} class B {} class T { function f() { break; } public A $p { set(B $v) {} } }', '\'break\' not in the \'loop\' or \'switch\' context'],
            'a break in a set hook taking an unrelated class' => ['class A {} class B {} class T { public A $p { set(B $v) { break; } } }', '\'break\' not in the \'loop\' or \'switch\' context'],
            'promoted set parameter of an unrelated class before a break' => ['class A {} class B {} class T { function __construct(public A $p { set(B $v) {} }) {} function f() { break; } }', 'Type of parameter $v of hook T::$p::set must be compatible with property type'],
            'magic method signature before a break' => ['class T { function __get() {} function f() { break; } }', 'Method T::__get() must take exactly 1 argument'],
            'a break in a magic method' => ['class T { function __get() { break; } }', '\'break\' not in the \'loop\' or \'switch\' context'],
            'interface method body before a break' => ['interface I { function f() {} function g(); } class T { function f() { break; } }', 'Interface function I::f() cannot contain body'],
            'abstract method body before a break' => ['abstract class T { abstract function f() {} function g() { break; } }', 'Abstract function T::f() cannot contain body'],
            'hook twice before a break' => ['class T { public $p { get => 1; get => 2; } function f() { break; } }', 'Cannot redeclare property hook "get"'],
            'a break in a hook, then the hook again' => ['class T { public $p { get { break; } get => 1; } }', '\'break\' not in the \'loop\' or \'switch\' context'],
            'unknown hook name before a break' => ['class T { public $p { foo {} } function f() { break; } }', 'Unknown hook "foo" for property T::$p, expected "get" or "set"'],
            'empty hook list before a break' => ['class T { public $p {} function f() { break; } }', 'Property hook list must not be empty'],
            'get with a parameter list before a break' => ['class T { public $p { get() => 1; } function f() { break; } }', 'get hook of property T::$p must not have a parameter list'],
            'set parameter by reference before a break' => ['class T { public $p { set(&$v) {} } function f() { break; } }', 'Parameter $v of set hook T::$p must not be pass-by-reference'],
            'unknown hook name after a get with a parameter list' => ['class C { public $p { get() => 1; foo {} } }', 'get hook of property C::$p must not have a parameter list'],
            'empty hook list of a function parameter' => ['function f($p {}) {}', 'Cannot declare promoted property outside a constructor'],
            'hook modifier after a compile error' => ['class A { public int $x { set(string $v) {} } } class B { public $p { public get => 1; } }', 'Cannot use the public modifier on a property hook'],
            'hook modifier after a break' => ['function f() { break; } class B { public $p { static get => 1; } }', 'Cannot use the static modifier on a property hook'],
            'unknown hook name after a property error' => ['class T { public private(set) $q; public $p { foo {} } }', 'Property with asymmetric visibility T::$q must have type'],
            'set parameter of an unrelated class after a hook error' => ['class A {} class B {} class T { public $q { get() => 1; } public A $p { set(B $v) {} } }', 'get hook of property T::$q must not have a parameter list'],
            'qualified built-in set type before a virtual default' => ['class C { public int $p = 1 { set(\\int $v) {} } }', 'Type declaration \'int\' must be unqualified'],
            'hook error after a set parameter of an unrelated class' => ['class A {} class B {} class T { public A $p { set(B $v) {} } public $q { get() => 1; } }', 'Type of parameter $v of hook T::$p::set must be compatible with property type'],
        ];
    }

    #[DataProvider('cases')]
    #[Test]
    public function theFirstErrorIsZends(string $source, string $first): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());

        foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $version) {
            $errors = $parser->parse('<?php ' . $source, new ParseConfig(targetVersion: $version))->diagnostics->errors();

            self::assertNotSame([], $errors, $version->name);
            self::assertSame($first, $errors[0]->message, $version->name);
        }
    }

    #[Test]
    public function theLinkerKeepsItsErrorAfterAnEarlierOneOfTheClass(): void
    {
        // Zend stops at the first break; the set hook after it is never compiled.
        $source = '<?php class A {} class B {} class T { function f() { break; } public A $p { set(B $v) {} } function g() { break; } }';
        $errors = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source)->diagnostics->errors();

        self::assertSame(
            [[9827, \strpos($source, 'break')], [9827, \strrpos($source, 'break')]],
            array_map(static fn($d): array => [$d->code, $d->span->startOffset], $errors),
        );
    }

    #[Test]
    public function theInstalledZendReportsWhatTheCasesRecord(): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('Property hooks need Zend 8.4.');
        }

        $dir = \sys_get_temp_dir() . '/parser-hook-order-' . \bin2hex(\random_bytes(6));
        self::assertTrue(\mkdir($dir));
        $path = $dir . '/case.php';

        try {
            foreach (self::cases() as $id => [$source, $first]) {
                self::assertNotFalse(\file_put_contents($path, '<?php ' . $source));
                $output = [];
                \exec(\escapeshellarg(PHP_BINARY) . ' -n -d display_errors=1 -l ' . \escapeshellarg($path) . ' 2>&1', $output);
                $fatal = \array_values(\array_filter($output, static fn(string $line): bool => \str_starts_with($line, 'Fatal error: ')));

                self::assertNotSame([], $fatal, $id);
                self::assertSame("Fatal error: {$first} in {$path} on line 1", $fatal[0], $id);
            }
        } finally {
            if (\is_file($path)) {
                \unlink($path);
            }

            \rmdir($dir);
        }
    }
}
