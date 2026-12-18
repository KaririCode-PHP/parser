<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Expr\StaticCallNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\ParentHookCall;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A parent hook call (`parent::$x::get()`) as Zend recognizes and checks
 * it, and the class scope runtime references need, against Zend's first
 * error. Recorded from Zend 8.4.28; zend_compile_parent_property_hook_call()
 * and zend_ensure_valid_class_fetch_type() are the same in 8.5 and 8.6.
 */
final class ParentHookCallTest extends TestCase
{
    /** @return array<string, array{string, ?string}> a source; Zend's first error */
    public static function sources(): array
    {
        return [
            'in its own hook' => ['class B { public $x; } class C extends B { public $x { get => parent::$x::get(); } }', null],
            'in a class without a parent' => ['class C { public $x { get => parent::$x::get(); } }', null],
            'PARENT in capitals' => ['class B {} class C extends B { function f() { return PARENT::$x::get(); } }', 'Must not use parent::$x::get() outside a property hook'],
            'GET in capitals' => ['class B {} class C extends B { function f() { return parent::$x::GET(); } }', 'Must not use parent::$x::GET() outside a property hook'],
            'GET in capitals in its hook' => ['class B { public $x; } class C extends B { public $x { get => parent::$x::GET(); } }', null],
            'another class' => ['class C { function f() { return A::$x::get(); } }', null],
            'another method' => ['class B { public $x; } class C extends B { public $x { get => parent::$x::foo(); } }', null],
            'a single-quoted name' => ['class B {} class C extends B { function f() { return parent::${\'x\'}::get(); } }', 'Must not use parent::$x::get() outside a property hook'],
            'a binary string name' => ['class B {} class C extends B { function f() { return parent::${b\'x\'}::get(); } }', 'Must not use parent::$x::get() outside a property hook'],
            'a double-quoted name' => ['class B {} class C extends B { function f() { return parent::${"x"}::get(); } }', 'Must not use parent::$x::get() outside a property hook'],
            'a hexadecimal name' => ['class B {} class C extends B { function f() { return parent::${0x1_0}::get(); } }', 'Must not use parent::$16::get() outside a property hook'],
            'a float name' => ['class B {} class C extends B { function f() { return parent::${1_0.5}::get(); } }', 'Must not use parent::$10.5::get() outside a property hook'],
            'an exponent name' => ['class B {} class C extends B { function f() { return parent::${1e3}::get(); } }', 'Must not use parent::$1000::get() outside a property hook'],
            'a method by a string' => ['class B {} class C extends B { function f() { return parent::$x::{\'get\'}(); } }', 'Must not use parent::$x::get() outside a property hook'],
            'a method by a variable' => ['class B {} class C extends B { function f($m) { return parent::$x::{$m}(); } }', null],
            'a parenthesized receiver' => ['class B {} class C extends B { function f() { return (parent::$x)::get(); } }', null],
            'qualified parent' => ['class B {} class C extends B { function f() { return \\parent::$x::get(); } }', 'Must not use parent::$x::get() outside a property hook'],
            'qualified parent in its hook' => ['class B { public $x; } class C extends B { public $x { get => \\parent::$x::get(); } }', null],
            'relative parent' => ['class B { public $x; public $y; } class C extends B { public $x { get => namespace\\parent::$y::get(); } }', 'Must not use parent::$y::get() in a different property ($x)'],
            'another class named parent' => ['class B {} class C extends B { function f() { return Foo\\parent::$x::get(); } }', null],
            'a closure' => ['class B {} class C extends B { function f() { return parent::$x::get(...); } }', 'Cannot create Closure for parent property hook call'],
            'a closure outside a class' => ['function f() { return parent::$x::get(...); }', 'Cannot use "parent" when no class scope is active'],
            'in a function' => ['function f() { return parent::$x::get(); }', 'Cannot use "parent" when no class scope is active'],
            'in a function of a method' => ['class B {} class C extends B { function f() { function g() { return parent::$x::get(); } } }', 'Cannot use "parent" when no class scope is active'],
            'in a closure of a function of a method' => ['class B {} class C extends B { function f() { function g() { return fn() => parent::$x::get(); } } }', 'Cannot use "parent" when no class scope is active'],
            'in an anonymous class of a function' => ['class B { public $x; } function f() { return new class extends B { public $x { get => parent::$x::get(); } }; }', null],
            'in a closure in its hook' => ['class B { public $x; } class C extends B { public $x { get => (fn() => parent::$x::get())(); } }', 'Must not use parent::$x::get() outside a property hook'],
            'in another property' => ['class B { public $x; public $y; } class C extends B { public $x { get => parent::$y::get(); } }', 'Must not use parent::$y::get() in a different property ($x)'],
            'in another hook' => ['class B { public $x; } class C extends B { public $x { set { parent::$x::get(); } } }', 'Must not use parent::$x::get() in a different property hook (set)'],
            'in a trait hook' => ['trait T { public $x { get => parent::$x::get(); } }', null],
            'self class in capitals in a function' => ['function f() { return SELF::class; }', 'Cannot use "self" when no class scope is active'],
            'qualified self class in a function' => ['function f() { return \\self::class; }', 'Cannot use "self" when no class scope is active'],
            'static in a function' => ['function f() { return new static; }', 'Cannot use "static" when no class scope is active'],
            'qualified self constant in a function' => ['function f() { return \\self::X; }', '\'\\self\' is an invalid class name'],
            'a property by a variable' => ['class B {} class C extends B { function f($y) { return parent::$$y::get(); } }', null],
            'a single-quoted name with escapes' => ['class B {} class C extends B { function f() { return parent::${\'a\\\'b\\\\c\\d\'}::get(); } }', 'Must not use parent::$a\'b\\c\\d::get() outside a property hook'],
            'a double-quoted name with an escape' => ['class B { public $x; } class C extends B { public $x { get => parent::${"\\x78"}::get(); } }', null],
            'at the top level' => ['parent::$x::get();', 'Cannot use "parent" when no class scope is active'],
            'a receiver by a call' => ['class B {} class C extends B { function f() { return f()::$x::get(); } }', null],
        ];
    }

    #[DataProvider('sources')]
    #[Test]
    public function theFirstErrorIsZends(string $source, ?string $message): void
    {
        $errors = (new PhpParser(new NameBinder(), new PhpTypeChecker()))
            ->parse('<?php ' . $source, new ParseConfig(targetVersion: PhpVersion::Php84))
            ->diagnostics->errors();

        self::assertSame($message, ($errors[0] ?? null)?->message);
    }

    /**
     * PHP 8.6 compiles a partial application of a parent hook call to a
     * closure Zend refuses to create, as it refuses `parent::$x::get(...)`
     * (php-src 8.6.0 partial_application/hook.phpt), in the order of
     * zend_compile_parent_property_hook_call(). Zend compiles no class
     * reference for the receiver, so a class without a parent gets no
     * second error.
     *
     * @return array<string, array{string, list<string>}> a source; the parser's errors
     */
    public static function partialApplications(): array
    {
        $closure = 'Cannot create Closure for parent property hook call';

        return [
            'in its own hook' => ['class B { public $x; } class C extends B { public $x { get => parent::$x::get(?); } }', [$closure]],
            'with an argument' => ['class B { public $x; } class C extends B { public $x { set { parent::$x::set(1, ?); } } }', [$closure]],
            'outside a hook' => ['class B {} class C extends B { function f() { return parent::$x::get(?); } }', [$closure]],
            'in a class without a parent' => ['class C { public $x { get => parent::$x::get(?); } }', [$closure]],
            'a method by a string' => ['class B {} class C extends B { function f() { return parent::$x::{\'SET\'}(?); } }', [$closure]],
            'outside a class' => ['function f() { return parent::$x::get(?); }', ['Cannot use "parent" when no class scope is active']],
            'another method' => ['class B { public $x; } class C extends B { public $x { get => parent::$x::foo(?); } }', []],
            'a dynamic receiver' => ['class C { function f($o) { return $o::$x::get(?); } }', []],
        ];
    }

    /** @param list<string> $messages */
    #[DataProvider('partialApplications')]
    #[Test]
    public function aPartialApplicationIsAClosureZendRefuses(string $source, array $messages): void
    {
        $errors = (new PhpParser(new NameBinder(), new PhpTypeChecker()))
            ->parse('<?php ' . $source, new ParseConfig(targetVersion: PhpVersion::Php86))
            ->diagnostics->errors();

        self::assertSame($messages, array_map(static fn($error): string => $error->message, $errors));
    }

    /**
     * Zend holds these names as strings and checks the call as a hook call;
     * the parser does not spell them, so it leaves an ordinary static call
     * and reports no error Zend may not raise.
     */
    #[Test]
    public function aNameTheParserCannotSpellLeavesAnOrdinaryCall(): void
    {
        foreach (['parent::${"\\x78"}::get();', "parent::\${<<<'E'\nx\nE}::get();"] as $source) {
            $ast = (new PhpParser())->parse('<?php ' . $source, new ParseConfig(bind: false, typeCheck: false))->ast;
            $call = $ast?->children()[0]?->children()[0] ?? null;

            self::assertInstanceOf(StaticCallNode::class, $call, $source);
            self::assertNull(ParentHookCall::of($call), $source);
        }
    }

    #[Test]
    public function aHookCallReportsAHookErrorAndAScopeAClassNameError(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $hook = $parser->parse('<?php class B {} class C extends B { function f() { return parent::$x::get(); } }', new ParseConfig(targetVersion: PhpVersion::Php84));
        $scope = $parser->parse('<?php function f() { return new self; }', new ParseConfig(targetVersion: PhpVersion::Php84));

        self::assertSame([DiagnosticCode::INVALID_PROPERTY_HOOK], array_map(static fn($error): int => $error->code, $hook->diagnostics->errors()));
        self::assertSame([DiagnosticCode::INVALID_CLASS_NAME], array_map(static fn($error): int => $error->code, $scope->diagnostics->errors()));
    }
}
