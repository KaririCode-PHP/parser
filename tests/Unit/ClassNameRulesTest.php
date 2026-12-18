<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\ClassNameRules;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A fully qualified `\self`, `\parent` or `\static` names no class where
 * Zend resolves a class name (zend_resolve_class_name()); every other name
 * is one it resolves. A relative `namespace\self` names none where Zend
 * resolves the name before anything else, and is a reserved word or a bad
 * class name where Zend asks for its fetch type first. Recorded from Zend
 * 8.4.28.
 */
final class ClassNameRulesTest extends TestCase
{
    /** @return array<string, array{string, ?string}> Zend compile verdicts for runtime references */
    public static function runtimeReferences(): array
    {
        $self = 'Cannot use "self" when no class scope is active';
        $static = 'Cannot use "static" when no class scope is active';
        $parent = 'Cannot use "parent" when no class scope is active';
        $missing = 'Cannot use "parent" when current class scope has no parent';

        return [
            'new' => ['function f() { return new self; }', $self],
            'relative' => ['function f() { return new namespace\SeLf; }', $self],
            'call' => ['function f() { return static::m(); }', $static],
            'property' => ['function f() { return parent::$x; }', $parent],
            'constant' => ['function f() { return self::X; }', $self],
            'literal' => ['function f() { return \self::class; }', $self],
            'relative literal' => ['function f() { return namespace\parent::class; }', $parent],
            'instanceof' => ['function f($x) { return $x instanceof self; }', $self],
            'folded operand' => ['function f() { return 1 instanceof self; }', null],
            'expression' => ['function f() { return new (self); }', null],
            'file scope restored' => ['function f() {} new self;', null],
            'parentless' => ['class C { function f() { return new parent; } }', $missing],
            'parent present' => ['class C extends B { function f() { return new parent; } }', null],
            'trait' => ['trait T { function f() { return new parent; } }', null],
            'closure' => ['$f = function () { return new self; };', null],
            'arrow' => ['class C { function f() { return static fn() => new parent; } }', null],
            'named function nested in method' => ['class C { function f() { function g() { return new self; } } }', $self],
            'function scope restored' => ['function f() { $f = fn() => new self; return new static; }', $static],
            'qualified suffix' => ['function f() { return new Foo\self; }', null],
        ];
    }

    #[DataProvider('runtimeReferences')]
    #[Test]
    public function runtimeClassScope(string $source, ?string $expected): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        foreach (PhpVersion::cases() as $version) {
            $config = new ParseConfig(targetVersion: $version);
            $code = '<?php ' . $source;
            self::assertFalse((new PhpParser())->parse($code, $config)->hasErrors());
            $errors = $parser->parse($code, $config)->diagnostics->errors();
            self::assertCount($expected === null ? 0 : 1, $errors, $version->name);
            if ($expected !== null) {
                self::assertSame(DiagnosticCode::INVALID_CLASS_NAME, $errors[0]->code);
                self::assertSame($expected, $errors[0]->message);
            }
        }
    }

    /** @return array<string, array{string, ?string}> a name as written; Zend's error */
    public static function names(): array
    {
        return [
            'self'                 => ['\self', "'\\self' is an invalid class name"],
            'parent'               => ['\parent', "'\\parent' is an invalid class name"],
            'static, in any case'  => ['\StAtIc', "'\\StAtIc' is an invalid class name"],
            'unqualified'          => ['self', null],
            'relative'             => ['namespace\self', null],
            'in a namespace'       => ['\Foo\self', null],
            'a longer name'        => ['\selfish', null],
            'a shorter name'       => ['\sel', null],
            'a class'              => ['\Foo', null],
            'the root'             => ['\\', null],
        ];
    }

    #[DataProvider('names')]
    #[Test]
    public function onlyAQualifiedRelativeNameIsInvalid(string $name, ?string $message): void
    {
        self::assertSame($message, ClassNameRules::message($name));
    }

    /** @return array<string, array{string, ?string}> a name as written; Zend's error where it resolves the name first */
    public static function resolvedNames(): array
    {
        return [
            'qualified'                       => ['\self', "'\\self' is an invalid class name"],
            'relative'                        => ['namespace\self', "'namespace\\self' is an invalid class name"],
            'relative, as written'            => ['NameSpace\Parent', "'namespace\\Parent' is an invalid class name"],
            'a relative class'                => ['namespace\Foo', null],
            'a class named like namespace'    => ['namespaceXself', null],
            'a qualified name ending in self' => ['\Vendor\X\self', null],
            'unqualified'                     => ['static', null],
        ];
    }

    #[DataProvider('resolvedNames')]
    #[Test]
    public function aRelativeNameIsInvalidWhereZendResolvesItFirst(string $name, ?string $message): void
    {
        self::assertSame($message, ClassNameRules::resolvedMessage($name));
    }

    #[Test]
    public function thePrefixZendDropsIsABackslashOrNamespace(): void
    {
        self::assertSame(
            [1, 10, 10, 0, 0, 0],
            array_map(ClassNameRules::prefixLength(...), ['\Foo', 'namespace\Foo', 'NAMESPACE\Foo', 'namespaceXFoo', 'namespace', 'Foo']),
        );
    }

    /** @return array<string, array{string, list<string>}> a source; the errors of 9831 */
    public static function sources(): array
    {
        $self = "'\\self' is an invalid class name";

        return [
            'new'                         => ['new \self;', [$self]],
            'new of an expression'        => ['new (\self);', []],
            'an anonymous class'          => ['new class extends \self {};', [$self]],
            'a static call'               => ['\self::f();', [$self]],
            'a partial application'       => ['\self::f(?);', [$self]],
            'a partial function'          => ['f(?);', []],
            'a class constant'            => ['\self::X;', [$self]],
            'a static property'           => ['\self::$x;', [$self]],
            'a class name'                => ['\self::CLASS;', []],
            'a parenthesized class'       => ['(\self)::X;', []],
            'instanceof'                  => ['$a instanceof \self;', [$self]],
            'instanceof a constant'       => ['0 instanceof \self;', []],
            'instanceof a parenthesized'  => ['$a instanceof (\self);', []],
            'a catch, its second type'    => ['try {} catch (E | \self $e) {}', [$self]],
            'extends'                     => ['class C extends \self {}', [$self]],
            'implements'                  => ['class C implements I, \self {}', [$self]],
            'extends, then implements'    => ['class C extends \parent implements \self {}', ["'\\parent' is an invalid class name"]],
            'interface extends'           => ['interface I extends \self {}', [$self]],
            'enum implements'             => ['enum E implements \self {}', [$self]],
            'an attribute'                => ['#[\self] function f() {}', [$self]],
            'a trait'                     => ['class C { use \self; }', [$self]],
            'insteadof'                   => ['class C { use T { T::f insteadof \self; } }', [$self]],
            'an alias'                    => ['class C { use T { \self::f as g; } }', [$self]],
            'an alias without a trait'    => ['class C { use T { f as g; } }', []],
            // Zend drops the branch a constant decides where it evaluates the
            // expression as a constant (an array element, a static variable's
            // initializer) and compiles it elsewhere: the check stays out of it.
            'a branch a constant decides' => ['$a = true ? 1 : \self::X;', []],
            'a branch a constant takes'   => ['$a = false ? 1 : \self::X;', [$self]],
            'a branch of a variable'      => ['$a = $b ? 1 : \self::X;', [$self]],
            'a decided right side'        => ['$a = 0 && \self::X;', []],
            'a relative class constant'   => ['class C { function f() { return namespace\self::X; } }', ["'namespace\\self' is an invalid class name"]],
            'a relative constant by a string' => ["class C { function f() { return namespace\\self::{'X'}; } }", ["'namespace\\self' is an invalid class name"]],
            'a relative constant by a variable' => ['class C { function f($x) { return namespace\self::{$x}; } }', []],
            'a relative static property'  => ['class C { function f() { return namespace\self::$x; } }', []],
            'a relative new'              => ['class C { function f() { return new namespace\static; } }', []],
            'a relative extends'          => ['class C extends namespace\self {}', ['Cannot use "self" as class name, as it is reserved']],
            'a relative implements'       => ['class C implements namespace\Static {}', ['Cannot use "Static" as interface name, as it is reserved']],
            'a relative trait'            => ['class C { use namespace\parent; }', ['Cannot use "parent" as trait name, as it is reserved']],
            'a relative catch'            => ['try {} catch (namespace\self $e) {}', ['Bad class name in the catch statement']],
            'a relative attribute'        => ['#[namespace\self] function f() {}', ["'namespace\\self' is an invalid class name"]],
            'a class named like namespace' => ['class C extends NamespaceXself {}', []],
            'a qualified name ending in self' => ['class C extends \Vendor\X\self {}', []],
        ];
    }

    /** @param list<string> $errors */
    #[DataProvider('sources')]
    #[Test]
    public function eachReferenceZendResolvesIsChecked(string $source, array $errors): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse('<?php ' . $source, new ParseConfig(targetVersion: PhpVersion::Php86));
        $found  = [];

        foreach ($result->diagnostics->errors() as $error) {
            if ($error->code === DiagnosticCode::INVALID_CLASS_NAME) {
                $found[] = $error->message;
            }
        }

        self::assertSame($errors, $found);
    }

    /**
     * From PHP 8.5 Zend evaluates a cast's operand, and compiles a static
     * method's callable and a closure in a constant expression; it resolves
     * their classes (php-src 8.5.13 and 8.6.0: zend_eval_const_expr(),
     * zend_compile_const_expr_class_reference(),
     * zend_compile_const_expr_closure()).
     *
     * @return array<string, array{string, ?string}> a source; its first error under PHP 8.5 and 8.6
     */
    public static function php85Sources(): array
    {
        return [
            'a cast in a constant'                    => ['class C { const X = (int) \self::Y; }', "'\\self' is an invalid class name"],
            "a static method's callable"              => ['class C { const X = \self::f(...); }', "'\\self' is an invalid class name"],
            "a callable of \\static"                => ['class C { const X = \static::f(...); }', "'\\static' is an invalid class name"],
            "a static method's callable of a string"  => ["class C { const X = 'Foo'::f(...); }", null],
            'new in a closure of a default'           => ['class C { function f($p = static function () { return new \self; }) {} }', "'\\self' is an invalid class name"],
            // The features of a closure in an attribute's argument reach the passes after the walk.
            'goto in a closure of an attribute'       => ['function f(#[A(static function () { goto a; })] $p = 1) {}', "'goto' to undefined label 'a'"],
        ];
    }

    #[DataProvider('php85Sources')]
    #[Test]
    public function fromPhp85AConstantExpressionResolvesMoreClasses(string $source, ?string $first): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());

        foreach ([PhpVersion::Php85, PhpVersion::Php86] as $version) {
            $errors = $parser->parse('<?php ' . $source, new ParseConfig(targetVersion: $version))->diagnostics->errors();
            self::assertSame($first, ($errors[0] ?? null)?->message, $version->name);
        }
    }

    #[Test]
    public function aNameIsReportedWhereItIs(): void
    {
        $bag    = new DiagnosticBag();
        $result = (new PhpParser())->parse('<?php new \self;', new ParseConfig(bind: false, typeCheck: false));
        self::assertNotNull($result->ast);
        (new PhpTypeChecker())->checkForVersion(
            ast: $result->ast,
            symbols: new \KaririCode\Parser\Core\Semantic\SymbolTable(),
            bag: $bag,
            context: new \KaririCode\Parser\ValueObject\SemanticContext(PhpVersion::Php84),
        );

        self::assertCount(1, $bag->errors());
        self::assertSame([10, 15], [$bag->errors()[0]->span->startOffset, $bag->errors()[0]->span->endOffset]);
    }
}
