<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Property Hook Rules — SPEC-002 §4 vs the PHP 8.4 compiler ────────
//
// Expected outcomes were verified with `php -l` (PHP 8.4.12): a code
// means Zend rejects the snippet with the matching fatal error; null
// means Zend compiles it. 9813 is a Warning (Zend compiles to "").

final class PropertyHookRulesTest extends TestCase
{
    /** @return array<string, array{string, ?string}> */
    public static function cases(): array
    {
        return [
            'grouped receiver' => ['class A extends B { function f() { return (parent::$x)::get(); } }', null],
            'computed receiver' => ['class A extends B { function f($v) { return parent::${$v}::get(); } }', null],
            'literal property' => ['class A extends B { public $x { get => parent::${"x"}::get(); } }', null],
            'numeric property' => ['class A extends B { public $x { get => parent::${0}::get(); } }', 'E9830'],
            'parent hook with no parent' => ['class A { public $x { get => parent::$x::get(); } }', null],
            'parent hook in another hook' => ['class A { public $x { set { parent::$x::get(); } } }', 'E9830'],
            'parent hook on another property' => ['class A { public $x { get => parent::$y::get(); } }', 'E9830'],
            'parent hook outside a hook' => ['class A extends B { function f() { return parent::$x::get(); } }', 'E9830'],
            'ordinary parent property' => ['class A { public $x { get => parent::$x; } }', 'E9831'],
            'parent set in set' => ['class A { public $x { set { parent::$x::set($value); } } }', null],
            'parent hook inside closure' => ['class A { public $x { get => fn() => parent::$x::get(); } }', 'E9830'],
            'backed &get with set'        => ['class A { public int $x { &get => $this->x; set => $value; } }', 'E9810'],
            'inherited &get with set'     => ['class P { public int $x { &get => $this->x; } } class A extends P { public int $x { set => $value; } }', 'E9810'],
            'unlinked &get with set'      => ['class A extends P { public int $x { &get => $this->x; set => $value; } }', null],
            'virtual &get with set'       => ['class A { private array $a = []; public array $x { &get { return $this->a; } set(array $v) { $this->a = $v; } } }', null],
            'readonly hooked property'    => ['class A { public readonly int $x { get => 1; } }', 'E9811'],
            'bodyless hook, concrete'     => ['class A { public int $x { get; } }', 'E9814'],
            'interface property'          => ['interface I { public int $x { get; } }', null],
            'abstract property'           => ['abstract class A { abstract public int $x { get; } }', null],
            'set param narrower'          => ['class A { public int $x { set(string $v) { $this->x = (int) $v; } } }', 'E9812'],
            'set param wider'             => ['class A { public int $x { set(int|string $v) { $this->x = (int) $v; } } }', null],
            'promoted hooked parameter'   => ['class A { public function __construct(public int $x { set => $value * 2; }) {} }', null],
            'asymmetric visibility'       => ['class A { public private(set) int $x = 0; }', null],
            '__PROPERTY__ inside hook'    => ['class A { public string $x { get => __PROPERTY__; } }', null],
            '__PROPERTY__ outside hook'   => ['function f() { return __PROPERTY__; }', 'W9813'],
        ];
    }

    #[DataProvider('cases')]
    #[Test]
    public function ruleMatchesCompiler(string $code, ?string $expected): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse("<?php {$code}", new ParseConfig());
        $found  = array_map(static fn($d): string => $d->severity->name[0] . $d->code, $result->diagnostics->all());

        self::assertSame($expected === null ? [] : [$expected], $found);
    }

    /**
     * An anonymous class in these messages has the name
     * zend_generate_anon_class_name() starts with: its parent's, else its
     * first interface's, else `class` (php -l of 8.4.28; Zend 8.6 also
     * prints the file and position it adds after a NUL byte).
     *
     * @return array<string, array{string, string}>
     */
    public static function anonymousClasses(): array
    {
        return [
            'below an imported class' => ['namespace N; use M\\Q as P; $o = new class extends P { public int $x { set(string $v) {} } };', 'Type of parameter $v of hook M\\Q@anonymous::$x::set must be compatible with property type'],
            'below an internal class' => ['$o = new class extends ArrayObject { public int $x { set(string $v) {} } };', 'Type of parameter $v of hook ArrayObject@anonymous::$x::set must be compatible with property type'],
            'with an interface' => ['interface I {} $o = new class implements I { public int $x { set(string $v) {} } };', 'Type of parameter $v of hook I@anonymous::$x::set must be compatible with property type'],
            'below a fully qualified class' => ['$o = new class extends \\ArrayObject { public int $x { set(string $v) {} } };', 'Type of parameter $v of hook ArrayObject@anonymous::$x::set must be compatible with property type'],
            'with a parent and an interface' => ['interface I {} $o = new class extends ArrayObject implements I { public int $x { set(string $v) {} } };', 'Type of parameter $v of hook ArrayObject@anonymous::$x::set must be compatible with property type'],
            'without either' => ['$o = new class { public int $x { set(string $v) {} } };', 'Type of parameter $v of hook class@anonymous::$x::set must be compatible with property type'],
            'linked, with an interface' => ['interface I {} $o = new class implements I { public int $p { &get => $this->p; set => $value; } };', 'Get hook of backed property I@anonymous::p with set hook may not return by reference'],
            'a magic method, with an interface' => ['interface I {} $o = new class implements I { function __get($a, $b) {} };', 'Method I@anonymous::__get() must take exactly 1 argument'],
            'an unknown hook name below an internal class' => ['$o = new class extends ArrayObject { public $p { foo => 1; } };', 'Unknown hook "foo" for property ArrayObject@anonymous::$p, expected "get" or "set"'],
            'an unknown hook name below an imported class' => ['namespace N; use M\\Q as P; $o = new class extends P { public $p { foo => 1; } };', 'Unknown hook "foo" for property M\\Q@anonymous::$p, expected "get" or "set"'],
            'a void property below a parent' => ['class A {} $o = new class extends A { public void $p; };', 'Property A@anonymous::$p cannot have type void'],
            'a private final constant, with an interface' => ['interface I {} $o = new class implements I { private final const X = 1; };', 'Private constant I@anonymous::X cannot be final as it is not visible to other classes'],
            'a callable property below an imported class' => ['namespace N; use M\\Q as P; $o = new class extends P { public callable $p; };', 'Property M\\Q@anonymous::$p cannot have type callable'],
            'a get parameter list, with an interface' => ['interface I {} $o = new class implements I { public $p { get() => 1; } };', 'get hook of property I@anonymous::$p must not have a parameter list'],
            'a set parameter by reference, without either' => ['$o = new class { public $p { set(&$v) {} } };', 'Parameter $v of set hook class@anonymous::$p must not be pass-by-reference'],
            'a set parameter of an unrelated class, without either' => ['class A {} class B {} $o = new class { public A $p { set(B $v) {} } };', 'Type of parameter $v of hook class@anonymous::$p::set must be compatible with property type'],
            'a set parameter of an unrelated class, below an internal class' => ['class A {} class B {} $o = new class extends ArrayObject { public A $p { set(B $v) {} } };', 'Type of parameter $v of hook ArrayObject@anonymous::$p::set must be compatible with property type'],
        ];
    }

    #[DataProvider('anonymousClasses')]
    #[Test]
    public function anAnonymousClassIsNamedAsZendNamesIt(string $code, string $message): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse("<?php {$code}", new ParseConfig(targetVersion: PhpVersion::Php84));

        self::assertSame([$message], array_map(static fn($d): string => $d->message, $result->diagnostics->errors()));
    }

    /**
     * The errors of hooks that Zend's compiler reports and its grammar
     * does not, which a parse reports itself when no PhpTypeChecker
     * follows it: a name other than get and set, and an empty list, of a
     * declared or a promoted property; a modifier other than final, which
     * Zend reports as it parses, either way.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function parsesAlone(): array
    {
        return [
            'an unknown hook name' => ['class C { public $p { foo => 1; } }', ['E9830 Unknown hook "foo" for property C::$p, expected "get" or "set"']],
            'unknown hook names, after a get' => ['namespace N; class C { public $p { get => 1; Foo => 2; bar {} } }', ['E9830 Unknown hook "Foo" for property N\\C::$p, expected "get" or "set"', 'E9830 Unknown hook "bar" for property N\\C::$p, expected "get" or "set"']],
            'an unknown hook name of a promoted property' => ['class C { function __construct(public $p { foo => 1; }) {} }', ['E9830 Unknown hook "foo" for property C::$p, expected "get" or "set"']],
            'an empty hook list' => ['class C { public $p {} }', ['E9830 Property hook list must not be empty']],
            'an empty hook list of a parameter' => ['class C { function __construct($p {}) {} }', ['E9830 Property hook list must not be empty']],
            'get and set in another case' => ['class C { public $p { GET => 1; Set {} } }', []],
            'a modifier on a hook' => ['class C { public $p { final public get => 1; } }', ['E9633 Cannot use the public modifier on a property hook']],
            'final twice on a hook' => ['class C { public $p { final final get => 1; } }', ['E9633 Multiple final modifiers are not allowed']],
            'a hook list on a second property' => ['class C { public $a, $b { get => 1; } }', ["E9610 Expected Comma|Semicolon, got '{'"]],
            // Zend compiles nothing that does not parse: the parse's errors only.
            'hook errors after a syntax error' => ['class C { public $p { foo => 1; } } function f( {}', ["E9601 Expected 'Identifier', got 'LeftBrace'"]],
            'hook errors beside a hook modifier' => ['class C { public $p { public get => 1; foo => 2; } public $q {} }', ['E9633 Cannot use the public modifier on a property hook']],
            // Zend does not compile the operand: no compiler error, the parser's still.
            'hook errors in an operand Zend does not compile' => ['$o = false && new class { public $p { foo => 1; } public $q {} };', []],
            'a hook modifier in an operand Zend does not compile' => ['$o = false && new class { public $p { public get => 1; } };', ['E9633 Cannot use the public modifier on a property hook']],
            // An anonymous class is named as Zend names it (zend_generate_anon_class_name()).
            'an unknown hook name below an internal class' => ['$o = new class extends ArrayObject { public $p { foo {} } };', ['E9830 Unknown hook "foo" for property ArrayObject@anonymous::$p, expected "get" or "set"']],
            'an unknown hook name below a class of the namespace' => ['namespace N; $o = new class extends Foo { public $p { foo {} } };', ['E9830 Unknown hook "foo" for property N\\Foo@anonymous::$p, expected "get" or "set"']],
            'an unknown hook name below an imported class' => ['namespace N; use X\\Y as Foo; $o = new class extends Foo { public $p { foo {} } };', ['E9830 Unknown hook "foo" for property X\\Y@anonymous::$p, expected "get" or "set"']],
            'an unknown hook name below a class of an imported namespace' => ['namespace N; use X\\Y; $o = new class extends Y\\Z { public $p { foo {} } };', ['E9830 Unknown hook "foo" for property X\\Y\\Z@anonymous::$p, expected "get" or "set"']],
            'an unknown hook name with a fully qualified interface' => ['namespace N; $o = new class implements \\Countable { public $p { foo {} } function count(): int { return 0; } };', ['E9830 Unknown hook "foo" for property Countable@anonymous::$p, expected "get" or "set"']],
            'an unknown hook name below a relative class' => ['namespace N; $o = new class extends namespace\\Foo { public $p { foo {} } };', ['E9830 Unknown hook "foo" for property N\\Foo@anonymous::$p, expected "get" or "set"']],
            'an unknown hook name without a parent or an interface' => ['namespace N; $o = new class { public $p { foo {} } };', ['E9830 Unknown hook "foo" for property class@anonymous::$p, expected "get" or "set"']],
            'an unknown hook name below a class named like a relative name' => ['namespace N; $o = new class extends Namespaced { public $p { foo {} } };', ['E9830 Unknown hook "foo" for property N\\Namespaced@anonymous::$p, expected "get" or "set"']],
            'an unknown hook name below a parent, with an interface' => ['$o = new class extends ArrayObject implements Countable { public $p { foo {} } };', ['E9830 Unknown hook "foo" for property ArrayObject@anonymous::$p, expected "get" or "set"']],
            'an unknown hook name after the import of another namespace' => ['namespace A { use X\\Foo; } namespace B { $o = new class extends Foo { public $p { foo {} } }; }', ['E9830 Unknown hook "foo" for property B\\Foo@anonymous::$p, expected "get" or "set"']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('parsesAlone')]
    #[Test]
    public function aParseAloneReportsWhatOnlyTheCompilerRejects(string $code, array $expected): void
    {
        $parser = new PhpParser();
        $errors = static fn(bool $optimize): array => array_map(
            static fn($d): string => "E{$d->code} {$d->message}",
            $parser->parse("<?php {$code}", new ParseConfig(optimize: $optimize))->diagnostics->errors(),
        );

        self::assertSame($expected, $errors(false));
        // A tree from the cache carries what its parse noted.
        self::assertSame($expected, $errors(true));
        self::assertSame($expected, $errors(true));
    }

    #[Test]
    public function withThePhpTypeCheckerAParseLeavesTheHookErrorsToIt(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $result = $parser->parse('<?php class C { public $p { foo => 1; } function __construct(public $q {}) {} }');

        self::assertSame(
            ['TypeCheck 9830 Unknown hook "foo" for property C::$p, expected "get" or "set"', 'TypeCheck 9830 Property hook list must not be empty'],
            array_map(static fn($d): string => "{$d->pass->name} {$d->code} {$d->message}", $result->diagnostics->errors()),
        );
        // Without its passes, the parser reports them itself.
        self::assertCount(2, $parser->parse('<?php class C { public $p { foo => 1; } function __construct(public $q {}) {} }', new ParseConfig(typeCheck: false))->diagnostics->errors());
        self::assertCount(2, $parser->parse('<?php class C { public $p { foo => 1; } function __construct(public $q {}) {} }', new ParseConfig(bind: false))->diagnostics->errors());
    }

    #[Test]
    public function aPropertyIsCheckedInTheOrderZendCompilesIt(): void
    {
        // zend_compile_prop_decl(): the default value, then the hooks, then
        // the attributes, each of which the type checker visits once.
        $source = '<?php class A { #[Foo(__PROPERTY__)] public string $x = __PROPERTY__ { get => $this->x . __PROPERTY__; } }';
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source);

        self::assertSame(
            [['W9813', \strpos($source, '__PROPERTY__', 40)], ['W9813', \strpos($source, '__PROPERTY__')]],
            array_map(static fn($d): array => [$d->severity->name[0] . $d->code, $d->span->startOffset], $result->diagnostics->all()),
        );
    }

    #[Test]
    public function aClosureInADefaultValueIsCompiledFromPhp85(): void
    {
        // PHP 8.5 compiles a closure of a constant expression as a function
        // (zend_compile_const_expr_closure()): a goto into a loop in its body
        // is an error, whether the property has hooks or not.
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());

        $sources = [
            'class C { public $p = static function () { goto a; while (1) { a: } }; }',
            'class C { public $p = static function () { goto a; while (1) { a: } } { get => $this->p; } }',
        ];

        foreach ($sources as $code) {
            foreach ([PhpVersion::Php85, PhpVersion::Php86] as $version) {
                $result = $parser->parse("<?php {$code}", new ParseConfig(targetVersion: $version));

                self::assertSame(["'goto' into loop or switch statement is disallowed"], array_map(static fn($d): string => $d->message, $result->diagnostics->errors()), "{$version->name}: {$code}");
            }
        }
    }

    #[Test]
    public function hooksAndAsymmetricVisibilityAreModelled(): void
    {
        $ast = (new PhpParser())->parse('<?php class A { public private(set) string $name { get => strtoupper($this->name); set => trim($value); } }', new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);

        $class = $ast->children()[0];
        self::assertInstanceOf(ClassNode::class, $class);
        $property = $class->members()[0];
        self::assertInstanceOf(PropertyNode::class, $property);
        self::assertSame('name', $property->name());
        self::assertSame('Private', $property->writeVisibility()?->name);
        self::assertCount(2, $property->hooks());
        self::assertFalse($property->isVirtual(), 'get reads $this->name and set is short-form: backed');
    }
}
