<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\ResourceExhausted;
use KaririCode\Parser\Core\Semantic\BuiltinAttributeRules;
use KaririCode\Parser\Core\Semantic\ControlFlowRules;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Core\Semantic\ScriptStructureRules;
use KaririCode\Parser\Core\Semantic\SymbolTable;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\SemanticContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SemanticConformanceClosureTest extends TestCase
{
    #[Test]
    public function scriptStructureStrictTypes(): void
    {
        $code = DiagnosticCode::INVALID_SCRIPT_STRUCTURE;
        $this->assertAllTargets([
            'strict_types valid 1' => ['<?php declare(strict_types=1);', null, null],
            'strict_types valid 0' => ['<?php declare(strict_types=0);', null, null],
            'strict_types hex 0x1' => ['<?php declare(strict_types=0x1);', null, null],
            'strict_types uppercase hex 0X1' => ['<?php declare(strict_types=0X1);', null, null],
            'strict_types bin 0b1' => ['<?php declare(strict_types=0b1);', null, null],
            'strict_types oct 01' => ['<?php declare(strict_types=01);', null, null],
            'strict_types oct 0o1' => ['<?php declare(strict_types=0o1);', null, null],
            'strict_types after shebang' => ["#!/usr/bin/env php\n<?php declare(strict_types=1);", null, null],
            'strict_types after ticks' => ['<?php declare(ticks=1); declare(strict_types=1);', null, null],
            'strict_types uppercase key' => ['<?php declare(STRICT_TYPES=2);', $code, 'strict_types declaration must have 0 or 1 as its value'],
            'strict_types after html' => ['hello <?php declare(strict_types=1);', $code, 'strict_types declaration must be the very first statement in the script'],
            'strict_types after shebang with trailing space' => ["#!/usr/bin/env php\n <?php declare(strict_types=1);", $code, 'strict_types declaration must be the very first statement in the script'],
            'strict_types after stmt' => ['<?php $a = 1; declare(strict_types=1);', $code, 'strict_types declaration must be the very first statement in the script'],
            'strict_types after namespace' => ['<?php namespace A; declare(strict_types=1);', $code, 'strict_types declaration must be the very first statement in the script'],
            'strict_types inside namespace' => ['<?php namespace A { declare(strict_types=1); }', $code, 'strict_types declaration must be the very first statement in the script'],
            'strict_types inside function' => ['<?php function f() { declare(strict_types=1); }', $code, 'strict_types declaration must be the very first statement in the script'],
            'strict_types block mode' => ['<?php declare(strict_types=1) { echo 1; }', $code, 'strict_types declaration must not use block mode'],
            'strict_types block mode with invalid value emits single error' => ['<?php declare(strict_types=2) { echo 1; }', $code, 'strict_types declaration must not use block mode'],
            'strict_types blocked with invalid value emits single error' => ['<?php $a = 1; declare(strict_types=2);', $code, 'strict_types declaration must be the very first statement in the script'],
            'strict_types value 2' => ['<?php declare(strict_types=2);', $code, 'strict_types declaration must have 0 or 1 as its value'],
            'strict_types float value' => ['<?php declare(strict_types=1.0);', $code, 'strict_types declaration must have 0 or 1 as its value'],
            'strict_types string value' => ['<?php declare(strict_types="1");', $code, 'strict_types declaration must have 0 or 1 as its value'],
            'strict_types unary expression' => ['<?php declare(strict_types=+1);', $code, 'declare(strict_types) value must be a literal'],
            'shebang followed by invalid declare still checks declare' => ["#!/usr/bin/env php\n<?php declare(strict_types=2);", $code, 'strict_types declaration must have 0 or 1 as its value'],
            'ticks followed by invalid declare still checks declare' => ['<?php declare(ticks=1); declare(strict_types=2);', $code, 'strict_types declaration must have 0 or 1 as its value'],
        ]);

        // Semicolon before strict_types is rejected in PHP 8.4 and allowed in PHP 8.5+.
        $this->assertTarget('<?php ; declare(strict_types=1);', PhpVersion::Php84, $code, 'strict_types declaration must be the very first statement in the script');
        $this->assertTarget('<?php ; declare(strict_types=1);', PhpVersion::Php85, null);
        $this->assertTarget('<?php ; declare(strict_types=1);', PhpVersion::Php86, null);

        self::assertNull(ScriptStructureRules::parseInteger(''));
        self::assertSame(0, ScriptStructureRules::parseInteger('0'));
        self::assertSame(1, ScriptStructureRules::parseInteger('0_1'));
        self::assertSame(1, ScriptStructureRules::parseInteger('0X1'));
        self::assertNull(ScriptStructureRules::parseInteger('0xGG'));
        self::assertNull(ScriptStructureRules::parseInteger('0b12'));
        self::assertNull(ScriptStructureRules::parseInteger('0o89'));
        self::assertNull(ScriptStructureRules::parseInteger('089'));
        self::assertNull(ScriptStructureRules::parseInteger('12a'));
        self::assertNull(ScriptStructureRules::parseInteger('0xFFFFFFFFFFFFFFFF'));
        self::assertNull(ScriptStructureRules::parseInteger('9223372036854775808'));
        self::assertSame(PHP_INT_MAX, ScriptStructureRules::parseInteger('0x7FFFFFFFFFFFFFFF'));
    }

    #[Test]
    public function scriptStructureNamespaces(): void
    {
        $code = DiagnosticCode::INVALID_SCRIPT_STRUCTURE;
        $this->assertAllTargets([
            'namespace after declare' => ['<?php declare(strict_types=1); namespace A;', null, null],
            'namespace after nop' => ['<?php ; namespace A;', null, null],
            'braced namespaces' => ['<?php namespace A {} namespace B { echo 1; }', null, null],
            'unbracketed namespaces' => ['<?php namespace A; echo 1; namespace B; echo 2;', null, null],
            'statement before namespace' => ['<?php $x = 1; namespace A;', $code, 'Namespace declaration statement has to be the very first statement or after any declare call in the script'],
            'html before namespace' => ['hi <?php namespace A;', $code, 'Namespace declaration statement has to be the very first statement or after any declare call in the script'],
            'mixed unbracketed then braced' => ['<?php namespace A; namespace B {}', $code, 'Cannot mix bracketed namespace declarations with unbracketed namespace declarations'],
            'mixed braced then unbracketed' => ['<?php namespace A {} namespace B;', $code, 'Cannot mix bracketed namespace declarations with unbracketed namespace declarations'],
            'code outside braced namespace' => ['<?php namespace A {} echo 1;', $code, 'No code may exist outside of namespace {}'],
            'halt after braced namespace (ns_080)' => ['<?php namespace A { echo "hi"; } __HALT_COMPILER(); namespace unprocessed { echo 1; } ?>data', null, null],
            'halt after multiple namespaces (bug70164)' => ['<?php namespace { echo __COMPILER_HALT_OFFSET__; } namespace Foo { echo \__COMPILER_HALT_OFFSET__; } __halt_compiler(); ?>', null, null],
            'halt with closing tag' => ['<?php namespace A {} __halt_compiler() ?>data', null, null],
            'halt without namespace' => ['<?php __halt_compiler(); data', null, null],
            'ordinary code before halt still invalid' => ['<?php namespace A {} echo 1; __halt_compiler();', $code, 'No code may exist outside of namespace {}'],
            'declare ticks before braced namespace valid' => ['<?php declare(ticks=1); namespace A {}', null, null],
            'declare ticks after braced namespace' => ['<?php namespace A {} declare(ticks=1);', $code, 'No code may exist outside of namespace {}'],
            'declare ticks between braced namespaces' => ['<?php namespace A {} declare(ticks=1); namespace B {}', $code, 'No code may exist outside of namespace {}'],
            'declare strict_types after braced namespace' => ['<?php namespace A {} declare(strict_types=1);', $code, 'strict_types declaration must be the very first statement in the script'],
        ]);

        $mixed = (new PhpParser(new NameBinder(), new PhpTypeChecker()))
            ->parse('<?php namespace A {} namespace B; echo 1;')
            ->diagnostics->errors();
        self::assertCount(2, $mixed);
        self::assertSame('Cannot mix bracketed namespace declarations with unbracketed namespace declarations', $mixed[0]->message);
        self::assertSame('No code may exist outside of namespace {}', $mixed[1]->message);
    }

    #[Test]
    public function enumDeclarations(): void
    {
        $code = DiagnosticCode::INVALID_ENUM_MEMBER;
        $this->assertAllTargets([
            'unit enum valid' => ['<?php enum E { case A; case a; const X = 1; public function f(): int { return 1; } }', null, null],
            'backed int enum valid' => ['<?php enum E: int { case A = 1; }', null, null],
            'backed string enum valid' => ['<?php enum E: string { case A = "a"; }', null, null],
            'backed uppercase INT valid' => ['<?php enum E: INT { case A = 1; }', null, null],
            'enum instance property' => ['<?php enum E { public int $x; }', $code, 'Enum E cannot include properties'],
            'enum static property' => ['<?php enum E { public static int $x; }', $code, 'Enum E cannot include properties'],
            'unit enum case with value' => ['<?php enum E { case A = 1; }', $code, 'Case A of non-backed enum E must not have a value'],
            'backed enum case missing value' => ['<?php enum E: int { case A; }', $code, 'Case A of backed enum E must have a value'],
            'enum invalid backing float' => ['<?php enum E: float { case A = 1.0; }', $code, 'Enum backing type must be int or string, float given'],
            'enum invalid backing nullable' => ['<?php enum E: ?int { case A = 1; }', $code, 'Enum backing type must be int or string, ?int given'],
            'enum invalid backing union' => ['<?php enum E: int|string { case A = 1; }', $code, 'Enum backing type must be int or string, string|int given'],
            'enum invalid backing intersection' => ['<?php enum E: A&B {}', $code, 'Enum backing type must be int or string, A&B given'],
            'enum duplicate case' => ['<?php enum E { case A; case A; }', $code, 'Cannot redefine class constant E::A'],
            'enum duplicate constant' => ['<?php enum E { const A = 1; const A = 2; }', $code, 'Cannot redefine class constant E::A'],
            'enum case collides with const' => ['<?php enum E { case A; const A = 1; }', $code, 'Cannot redefine class constant E::A'],
        ]);
    }

    #[Test]
    public function parameterAndCatchConstraints(): void
    {
        $code = DiagnosticCode::INVALID_PARAMETER_NAME;
        $mod = DiagnosticCode::INVALID_MEMBER_MODIFIER;
        $this->assertAllTargets([
            'ordinary parameters' => ['<?php function f($_server, $argc, ...$rest) {}', null, null],
            'this parameter' => ['<?php function f($this) {}', $code, 'Cannot use $this as parameter'],
            'closure this parameter' => ['<?php $f = function ($this) {};', $code, 'Cannot use $this as parameter'],
            'arrow this parameter' => ['<?php $f = fn ($this) => 1;', $code, 'Cannot use $this as parameter'],
            'hook set this parameter' => ['<?php class C { public int $x { set(int $this) {} } }', $code, 'Cannot use $this as parameter'],
            'GLOBALS parameter' => ['<?php function f($GLOBALS) {}', $code, 'Cannot re-assign auto-global variable GLOBALS'],
            '_SERVER parameter' => ['<?php function f($_SERVER) {}', $code, 'Cannot re-assign auto-global variable _SERVER'],
            '_GET parameter' => ['<?php function f($_GET) {}', $code, 'Cannot re-assign auto-global variable _GET'],
            'duplicate parameter name' => ['<?php function f($a, $a) {}', $code, 'Redefinition of parameter $a'],
            'variadic not last' => ['<?php function f(...$a, $b) {}', $code, 'Only the last parameter can be variadic'],
            'variadic with default' => ['<?php function f(...$a = []) {}', $code, 'Variadic parameter cannot have a default value'],
            'promoted in method' => ['<?php class C { public function f(public int $x) {} }', $code, 'Cannot declare promoted property outside a constructor'],
            'promoted in uppercase constructor valid' => ['<?php class C { public function __CONSTRUCT(public int $x) {} }', null, null],
            'promoted in function' => ['<?php function f(public int $x) {}', $code, 'Cannot declare promoted property outside a constructor'],
            'promoted in abstract ctor' => ['<?php abstract class C { abstract public function __construct(public int $x); }', $code, 'Cannot declare promoted property in an abstract constructor'],
            'promoted in interface ctor' => ['<?php interface I { public function __construct(public int $x); }', $code, 'Cannot declare promoted property in an abstract constructor'],
            'promoted readonly untyped outside ctor emits promotion error only' => ['<?php function f(public readonly $x) {}', $code, 'Cannot declare promoted property outside a constructor'],
            'promoted variadic' => ['<?php class C { public function __construct(public int ...$x) {} }', $code, 'Cannot declare variadic promoted property'],
            'promoted readonly untyped' => ['<?php class C { public function __construct(public readonly $x) {} }', $mod, 'Readonly property C::$x must have type'],
            'readonly class promoted untyped' => ['<?php readonly class C { public function __construct(public $x) {} }', $mod, 'Readonly property C::$x must have type'],
            'promoted readonly with default valid' => ['<?php class C { public function __construct(public readonly int $x = 1) {} }', null, null],
            'catch $this' => ['<?php try {} catch (Exception $this) {}', $code, 'Cannot re-assign $this'],
        ]);
    }

    #[Test]
    public function argumentOrderConstraints(): void
    {
        $code = DiagnosticCode::INVALID_ARGUMENT_ORDER;
        $this->assertAllTargets([
            'named after positional' => ['<?php f(1, b: 2);', null, null],
            'named after unpack' => ['<?php f(...$args, b: 2);', null, null],
            'all named' => ['<?php f(a: 1, b: 2);', null, null],
            'first-class callable' => ['<?php f(...);', null, null],
            'function positional after named' => ['<?php f(a: 1, 2);', $code, 'Cannot use positional argument after named argument'],
            'multiple positional after named emits once' => ['<?php f(a: 1, 2, 3);', $code, 'Cannot use positional argument after named argument'],
            'method positional after named' => ['<?php $o->f(a: 1, 2);', $code, 'Cannot use positional argument after named argument'],
            'nullsafe positional after named' => ['<?php $o?->f(a: 1, 2);', $code, 'Cannot use positional argument after named argument'],
            'static positional after named' => ['<?php C::f(a: 1, 2);', $code, 'Cannot use positional argument after named argument'],
            'constructor positional after named' => ['<?php new C(a: 1, 2);', $code, 'Cannot use positional argument after named argument'],
            'unpack after named' => ['<?php f(a: 1, ...$args);', $code, 'Cannot use argument unpacking after named arguments'],
            'attribute positional after named' => ['<?php #[Attr(a: 1, 2)] class C {}', $code, 'Cannot use positional argument after named argument'],
            'attribute unpack after named' => ['<?php #[Attr(a: 1, ...$a)] class C {}', $code, 'Cannot use unpacking in attribute argument list'],
        ]);

        // PHP 8.6 partial application placeholders after named args are handled by PartialSignatureRules.
        $this->assertTarget('<?php f(a: 1, ...);', PhpVersion::Php86, null);
    }

    #[Test]
    public function literalDefaultsAndTypedConstants(): void
    {
        $code = DiagnosticCode::INVALID_DECLARATION_TYPE;
        $this->assertAllTargets([
            'numeric conversion of true' => ['<?php function f(int $x = +true) {}', null, null],
            'true mismatch' => ['<?php function f(string $x = true) {}', $code, 'Cannot use bool as default value for parameter $x of type string'],
            'heredoc' => ["<?php function f(int \$x = <<<TXT\nhello\nTXT\n) {}", $code, 'Cannot use string as default value for parameter $x of type int'],
            'promoted null' => ['<?php class C { function __construct(public int $x = null) {} }', $code, 'Cannot use null as default value for parameter $x of type int'],
            'implicit nullable' => ['<?php function f(int $x = null) {}', null, null],
            'integer widening' => ['<?php class C { public float $x = 1; }', null, null],
            'symbolic value' => ['<?php class C { const int X = VALUE; }', null, null],
            'typed constant' => ['<?php class C { const int X = "s"; }', $code, 'Cannot use string as value for class constant C::X of type int'],
            'boolean mismatch' => ['<?php function f(float $arg = false) {}', $code, 'Cannot use bool as default value for parameter $arg of type float'],
            'literal boolean' => ['<?php function f(true $x = true, false $y = false) {}', null, null],
            'null property' => ['<?php class C { public int $x = null; }', $code, 'Default value for property of type int may not be null. Use the nullable type ?int to allow null default value'],
            'property boolean spelling' => ['<?php class C { public true $p = false; }', $code, 'Cannot use false as default value for property C::$p of type true'],
            'property true' => ['<?php class C { public int $p = true; }', $code, 'Cannot use true as default value for property C::$p of type int'],
            'property intersection' => ['<?php class C { public A&B $p = null; }', $code, 'Cannot use null as default value for property C::$p of type A&B'],
            'overflow promotes' => ['<?php function f(int $x = 9223372036854775808) {}', $code, 'Cannot use float as default value for parameter $x of type int'],
            'signed float' => ['<?php function f(int $x = -1.25) {}', $code, 'Cannot use float as default value for parameter $x of type int'],
            'positive int' => ['<?php function f(string $x = +1) {}', $code, 'Cannot use int as default value for parameter $x of type string'],
            'signed widening' => ['<?php function f(float $x = -1) {}', null, null],
            'scalar list' => ['<?php function f(int $x = [1, 2]) {}', $code, 'Cannot use array as default value for parameter $x of type int'],
            'literal keys' => ['<?php function f(int $x = [1 => 2]) {}', $code, 'Cannot use array as default value for parameter $x of type int'],
            'line number' => ['<?php function f(string $x = __LINE__) {}', $code, 'Cannot use int as default value for parameter $x of type string'],
            'deferred list' => ['<?php function f(int $x = [1, VALUE]) {}', null, null],
            'deferred key' => ['<?php function f(int $x = [KEY => 1]) {}', null, null],
            'deferred unpack' => ['<?php function f(int $x = [...ITEMS]) {}', null, null],
            'iterable' => ['<?php function f(iterable $x = []) {}', null, null],
            'nullable promoted' => ['<?php class C { function __construct(public ?int $x = null) {} }', null, null],
            'union' => ['<?php class C { const float|string X = 42; }', null, null],
            'mixed' => ['<?php class C { public mixed $p = true; }', null, null],
            'null constant' => ['<?php class C { const int A = null; }', $code, 'Cannot use null as value for class constant C::A of type int'],
        ]);
    }

    #[Test]
    public function missingArrayItemDoesNotAlsoReportDefaultTypeMismatch(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $result = $parser->parse('<?php function f(int $x = [1,,2]) {}');
        $errors = $result->diagnostics->errors();
        self::assertCount(1, $errors);
        self::assertSame('Cannot use empty array elements in arrays', $errors[0]->message);
    }

    #[Test]
    public function memberModifiersAndDuplicates(): void
    {
        $code = DiagnosticCode::INVALID_MEMBER_MODIFIER;
        // Zend refuses these modifiers as it parses them (ModifierRules).
        $parsed = DiagnosticCode::INVALID_MODIFIER;
        $this->assertAllTargets([
            'abstract final class' => ['<?php abstract final class C {}', $parsed, 'Cannot use the final modifier on an abstract class'],
            'abstract final method' => ['<?php abstract class C { abstract final public function f(); }', $parsed, 'Cannot use the final modifier on an abstract method'],
            'private final const' => ['<?php class C { private final const A = 1; }', $code, 'Private constant C::A cannot be final as it is not visible to other classes'],
            'interface private const' => ['<?php interface I { private const A = 1; }', $code, 'Access type for interface constant I::A must be public'],
            'interface public const valid' => ['<?php interface I { public const A = 1; }', null, null],
            'interface property without hooks' => ['<?php interface I { public int $x; }', $code, 'Interfaces may only include hooked properties'],
            'interface readonly property prefers interface error' => ['<?php interface I { public readonly $x; }', $code, 'Interfaces may only include hooked properties'],
            'interface private hooked property' => ['<?php interface I { private int $x { get; } }', $code, 'Property in interface cannot be protected or private'],
            'interface public hooked property valid' => ['<?php interface I { public int $x { get; } }', null, null],
            'abstract property without hooks' => ['<?php abstract class C { abstract public int $x; }', $code, 'Only hooked properties may be declared abstract'],
            'abstract property with hook valid' => ['<?php abstract class C { abstract public int $x { get; } }', null, null],
            'static readonly property' => ['<?php class C { public static readonly int $x; }', $code, 'Static property C::$x cannot be readonly'],
            'readonly class static property' => ['<?php readonly class C { public static int $x; }', $code, 'Static property C::$x cannot be readonly'],
            'readonly untyped property' => ['<?php class C { public readonly $x; }', $code, 'Readonly property C::$x must have type'],
            'readonly class untyped property' => ['<?php readonly class C { public $x; }', $code, 'Readonly property C::$x must have type'],
            'duplicate class constant' => ['<?php class C { const A = 1; const A = 2; }', $code, 'Cannot redefine class constant C::A'],
            'case-distinct class constants valid' => ['<?php class C { const A = 1; const a = 2; }', null, null],
            'duplicate class property' => ['<?php class C { public int $a; public int $a; }', $code, 'Cannot redeclare C::$a'],
            'promoted collides with explicit property' => ['<?php class C { public int $a; public function __construct(public int $a) {} }', $code, 'Cannot redeclare C::$a'],
            'uppercase constructor promoted collides with explicit property' => ['<?php class C { public int $a; public function __CONSTRUCT(public int $a) {} }', $code, 'Cannot redeclare C::$a'],
            'non-readonly anon class inside readonly class' => ['<?php readonly class C { public function f() { return new class { public static int $x; public $y; }; } }', null, null],
        ]);

        // Static asymmetric visibility: rejected in PHP 8.4, allowed in PHP 8.5+.
        $this->assertTarget('<?php class C { public private(set) static int $x; }', PhpVersion::Php84, $code, 'Static property may not have asymmetric visibility');
        $this->assertTarget('<?php class C { public private(set) static int $x; }', PhpVersion::Php85, null);
        $this->assertTarget('<?php class C { public private(set) static int $x; }', PhpVersion::Php86, null);

        // Readonly property default: rejected in PHP 8.4/8.5, allowed in PHP 8.6.
        $this->assertTarget('<?php class C { public readonly int $x = 1; }', PhpVersion::Php84, $code, 'Readonly property C::$x cannot have default value');
        $this->assertTarget('<?php class C { public readonly int $x = 1; }', PhpVersion::Php85, $code, 'Readonly property C::$x cannot have default value');
        $this->assertTarget('<?php class C { public readonly int $x = 1; }', PhpVersion::Php86, null);
    }

    #[Test]
    public function nullableUnionAndContextTypes(): void
    {
        $code = DiagnosticCode::INVALID_DECLARATION_TYPE;
        $this->assertAllTargets([
            'valid standalone and union types' => ['<?php function f(mixed $a, ?X $b, int|string $c): void {}', null, null],
            'nullable mixed' => ['<?php function f(?mixed $x) {}', $code, 'Type mixed cannot be marked as nullable since mixed already includes null'],
            'nullable uppercase MIXED' => ['<?php function f(?MIXED $x) {}', $code, 'Type mixed cannot be marked as nullable since mixed already includes null'],
            'nullable null' => ['<?php function f(?null $x) {}', $code, 'null cannot be marked as nullable'],
            'nullable void' => ['<?php function f(): ?void {}', $code, 'Void can only be used as a standalone type'],
            'nullable void param prefers nullable message' => ['<?php function f(?void $x) {}', $code, 'Void can only be used as a standalone type'],
            'nullable never' => ['<?php function f(): ?never {}', $code, 'never can only be used as a standalone type'],
            'mixed union' => ['<?php function f(mixed|int $x) {}', $code, 'Type mixed can only be used as a standalone type'],
            'void union' => ['<?php function f(): void|int {}', $code, 'Void can only be used as a standalone type'],
            'never union' => ['<?php function f(): never|int {}', $code, 'never can only be used as a standalone type'],
            'duplicate case-insensitive union' => ['<?php function f(int|INT $x) {}', $code, 'Duplicate type int is redundant'],
            'iterable array redundancy' => ['<?php function f(iterable|array $x) {}', $code, 'Duplicate type array is redundant'],
            'bool false redundancy' => ['<?php function f(bool|false $x) {}', $code, 'Duplicate type false is redundant'],
            'bool true redundancy' => ['<?php function f(bool|true $x) {}', $code, 'Duplicate type true is redundant'],
            'true false redundancy' => ['<?php function f(true|false $x) {}', $code, 'Type contains both true and false, bool must be used instead'],
            'void parameter' => ['<?php function f(void $x) {}', $code, 'void cannot be used as a parameter type'],
            'never parameter' => ['<?php function f(never $x) {}', $code, 'never cannot be used as a parameter type'],
            'static parameter' => ['<?php class C { function f(?static $x) {} }', $code, 'Cannot use the static modifier on a parameter'],
            'static param outside class reports scope first' => ['<?php function f(?static $x) {}', $code, 'Cannot use "static" when no class scope is active'],
            'promoted callable property' => ['<?php class C { public function __construct(public callable $x) {} }', $code, 'Property C::$x cannot have type callable'],
            'void property' => ['<?php class C { public void $x; }', $code, 'Property C::$x cannot have type void'],
            'never property' => ['<?php class C { public never $x; }', $code, 'Property C::$x cannot have type never'],
            'callable property' => ['<?php class C { public callable $x; }', $code, 'Property C::$x cannot have type callable'],
            'union callable property' => ['<?php class C { public int|callable $x; }', $code, 'Property C::$x cannot have type callable|int'],
            'void class constant' => ['<?php class C { const void X = 1; }', $code, 'Class constant C::X cannot have type void'],
            'never class constant' => ['<?php class C { const never X = 1; }', $code, 'Class constant C::X cannot have type never'],
            'callable class constant' => ['<?php class C { const callable X = 1; }', $code, 'Class constant C::X cannot have type callable'],
            'qualified builtin int' => ['<?php function f(\int $x) {}', $code, "Type declaration 'int' must be unqualified"],
            'qualified uppercase INT' => ['<?php function f(\INT $x) {}', $code, "Type declaration 'int' must be unqualified"],
            'qualified builtin iterable' => ['<?php function f(\iterable $x) {}', $code, "Type declaration 'iterable' must be unqualified"],
            'self outside class' => ['<?php function f(self $x) {}', $code, 'Cannot use "self" when no class scope is active'],
            'parent outside class' => ['<?php function f(): parent {}', $code, 'Cannot use "parent" when no class scope is active'],
            'static outside class' => ['<?php function f(): static {}', $code, 'Cannot use "static" when no class scope is active'],
            'parent in class without parent' => ['<?php class C { function f(parent $x) {} }', $code, 'Cannot use "parent" when current class scope has no parent'],
            'parent in interface' => ['<?php interface I { function f(parent $x); }', $code, 'Cannot use "parent" when current class scope has no parent'],
            'parent in enum' => ['<?php enum E { function f(parent $x) {} }', $code, 'Cannot use "parent" when current class scope has no parent'],
            'parent in trait valid' => ['<?php trait T { function f(parent $x): static {} }', null, null],
            'closure inherits class scope valid' => ['<?php class C { function f() { return function (self $x): static {}; } }', null, null],
            'arrow inherits class scope valid' => ['<?php class B extends A { function f() { return fn (self $x): parent => $this; } }', null, null],
            'nested function resets class scope for param' => ['<?php class C { function f() { function g(self $x) {} } }', $code, 'Cannot use "self" when no class scope is active'],
            'nested function resets class scope for self return' => ['<?php class C { function f() { function g(): self {} } }', $code, 'Cannot use "self" when no class scope is active'],
            'nested function resets class scope for static return' => ['<?php class C { function f() { function g(): static {} } }', $code, 'Cannot use "static" when no class scope is active'],
            'nested function resets class scope for parent return' => ['<?php class B extends A { function f() { function g(): parent {} } }', $code, 'Cannot use "parent" when no class scope is active'],
        ]);

        // `static` joins the built-in types in PHP 8.5: before, `\static` is a class name Zend refuses.
        $this->assertTarget('<?php class C { function f(): \static {} }', PhpVersion::Php84, $code, "'\\static' is an invalid class name");
        $this->assertTarget('<?php class C { function f(): \static {} }', PhpVersion::Php85, $code, "Type declaration 'static' must be unqualified");
        $this->assertTarget('<?php class C { function f(): \static {} }', PhpVersion::Php86, $code, "Type declaration 'static' must be unqualified");
    }

    /**
     * A name in a type as zend_compile_single_typename() reads it: by its
     * string after `\` or `namespace\`, not as a name that merely starts
     * with `namespace`; a built-in only when unqualified, its context rules
     * in any case; under 8.4, `namespace\static` is the class `static`,
     * unresolved, as Zend prints it. Recorded from Zend 8.4.28.
     */
    #[Test]
    public function namesInTypesAsZendReadsThem(): void
    {
        $code = DiagnosticCode::INVALID_DECLARATION_TYPE;
        $this->assertAllTargets([
            'a class named like namespace' => ['<?php function f(NamespaceXint $x) {}', null, null],
            'a built-in in capitals'       => ['<?php function f(VOID $x) {}', $code, 'void cannot be used as a parameter type'],
        ]);

        $duplicate = '<?php namespace N; class C { function f(): namespace\static|namespace\static {} }';
        $this->assertTarget($duplicate, PhpVersion::Php84, $code, 'Duplicate type static is redundant');
        $this->assertTarget($duplicate, PhpVersion::Php85, $code, "Type declaration 'static' must be unqualified");
        $this->assertTarget('<?php namespace N; class C { function f(): namespace\static|object {} }', PhpVersion::Php84, $code, 'Type static|object contains both object and a class type, which is redundant');

        // A class named as a type keyword keeps a `\` in the checks, never in a message.
        foreach (['(\array&I)|(I&\array)', '(\array&I)|(\array&I&J)', '(\callable&I)|object'] as $type) {
            $errors = (new PhpParser(new NameBinder(), new PhpTypeChecker()))
                ->parse("<?php function f({$type} \$x) {}", new ParseConfig(targetVersion: PhpVersion::Php84))
                ->diagnostics->errors();
            self::assertCount(1, $errors, $type);
            self::assertSame($code, $errors[0]->code, $type);
            self::assertStringNotContainsString('\\', $errors[0]->message, $type);
        }
    }

    #[Test]
    public function intersectionAndDnfTypes(): void
    {
        $code = DiagnosticCode::INVALID_DECLARATION_TYPE;
        $this->assertAllTargets([
            'valid intersection and distinct DNF' => ['<?php function f(X&Y $a, (X&Y)|(X&Z)|null $b, (A&B&C)|(A&D) $c) {}', null, null],
            'builtin in intersection' => ['<?php function f(int&X $x) {}', $code, 'Type int cannot be part of an intersection type'],
            'builtin in DNF' => ['<?php function f((X&int)|null $x) {}', $code, 'Type int cannot be part of an intersection type'],
            'qualified builtin in intersection' => ['<?php function f(\INT&X $x) {}', $code, "Type declaration 'int' must be unqualified"],
            'qualified relative in intersection' => ['<?php class C { function f(\SELF&X $x) {} }', $code, "'\\SELF' is an invalid class name"],
            'static in intersection' => ['<?php class C { function f(): static&Countable {} }', $code, 'Type static cannot be part of an intersection type'],
            'duplicate in intersection' => ['<?php function f(A&a $x) {}', $code, 'Duplicate type a is redundant'],
            'duplicate DNF sets' => ['<?php function f((A&B)|(B&A) $x) {}', $code, 'Type a&b is redundant with type a&b'],
            'DNF subset right more restrictive' => ['<?php function f((A&B)|(A&B&C) $x) {}', $code, 'Type a&b&c is redundant as it is more restrictive than type a&b'],
            'DNF subset left more restrictive' => ['<?php function f((A&B&C)|(A&B) $x) {}', $code, 'Type a&b&c is redundant as it is more restrictive than type a&b'],
            'DNF subset reordered' => ['<?php function f((A&B)|(C&A&B) $x) {}', $code, 'Type a&b&c is redundant as it is more restrictive than type a&b'],
            'redundant DNF subset' => ['<?php function f((A&B)|A $x) {}', $code, 'Type is redundant as it is more restrictive than type a'],
            'union redundancy before DNF check' => ['<?php function f(bool|true|(A&B)|(A&B) $x) {}', $code, 'Duplicate type true is redundant'],
            'self in intersection outside class' => ['<?php function f(self&Countable $x) {}', $code, null],
        ]);

        // self&X and parent&X in intersections: rejected in PHP 8.4, allowed in PHP 8.5+.
        $this->assertTarget('<?php class C { function f(self&Countable $x) {} }', PhpVersion::Php84, $code, 'Type self cannot be part of an intersection type');
        $this->assertTarget('<?php class C { function f(self&Countable $x) {} }', PhpVersion::Php85, null);
        $this->assertTarget('<?php class C { function f(self&Countable $x) {} }', PhpVersion::Php86, null);
        $this->assertTarget('<?php class B extends A { function f(parent&Countable $x) {} }', PhpVersion::Php84, $code, 'Type parent cannot be part of an intersection type');
        $this->assertTarget('<?php class B extends A { function f(parent&Countable $x) {} }', PhpVersion::Php85, null);
    }

    #[Test]
    public function returnAndYieldScopes(): void
    {
        $code = DiagnosticCode::INVALID_NEVER_RETURN;
        $this->assertAllTargets([
            'never throw valid' => ['<?php function f(): never { throw new Exception(); }', null, null],
            'never nested closure return valid' => ['<?php function f(): never { $g = function () { return 1; }; throw new Exception(); }', null, null],
            'never nested function return valid' => ['<?php function f(): never { function g() { return 1; } throw new Exception(); }', null, null],
            'never arrow throw valid' => ['<?php $f = fn (): never => throw new Exception();', null, null],
            'never arrow int valid' => ['<?php $f = fn (): never => 1;', null, null],
            'never arrow yield' => ['<?php $f = fn (): never => yield 1;', $code, 'Generator return type must be a supertype of Generator, never given'],
            'void arrow int' => ['<?php $f = fn (): void => 1;', $code, 'A void function must not return a value'],
            'void arrow call' => ['<?php $f = fn (): void => foo();', $code, 'A void function must not return a value'],
            'void arrow throw' => ['<?php $f = fn (): VOID => throw new Exception();', $code, 'A void function must not return a value'],
            'never bare return' => ['<?php function f(): never { return; }', $code, 'A never-returning function must not return'],
            'never uppercase return' => ['<?php function f(): NEVER { return; }', $code, 'A never-returning function must not return'],
            'never value return' => ['<?php function f(): never { return 1; }', $code, 'A never-returning function must not return'],
            'never method return' => ['<?php class C { public function f(): never { return; } }', $code, 'A never-returning method must not return'],
            'never closure return' => ['<?php $f = function (): never { return; };', $code, 'A never-returning function must not return'],
            'never yield' => ['<?php function f(): never { yield 1; }', $code, 'Generator return type must be a supertype of Generator, never given'],
            'void bare return valid' => ['<?php function f(): void { return; }', null, null],
            'void nested closure return valid' => ['<?php function f(): void { $g = function () { return 1; }; }', null, null],
            'void value return' => ['<?php function f(): void { return 1; }', $code, 'A void function must not return a value'],
            'void uppercase return' => ['<?php function f(): VOID { return 1; }', $code, 'A void function must not return a value'],
            'void null return' => ['<?php function f(): void { return null; }', $code, 'A void function must not return a value (did you mean "return;" instead of "return null;"?)'],
            'void yield' => ['<?php function f(): void { yield 1; }', $code, 'Generator return type must be a supertype of Generator, void given'],
            'set hook bare return valid' => ['<?php class C { public int $x { set { return; } } }', null, null],
            'set hook value return' => ['<?php class C { public int $x { set { return 1; } } }', $code, 'A void method must not return a value'],
            'get hook value return valid' => ['<?php class C { public int $x { get { return 1; } } }', null, null],
        ]);
    }

    #[Test]
    public function returnsAndGeneratorsAsZendCompilesThem(): void
    {
        $code = DiagnosticCode::INVALID_NEVER_RETURN;
        $typed = static fn(string $kind, bool $null): string => "A {$kind} with return type must return a value" . ($null ? ' (did you mean "return null;" instead of "return;"?)' : '');
        $generator = static fn(string $type): string => "Generator return type must be a supertype of Generator, {$type} given";
        $this->assertAllTargets([
            'typed bare return' => ['<?php function f(): int { return; }', $code, $typed('function', false)],
            'nullable bare return' => ['<?php function f(): ?int { return; }', $code, $typed('function', true)],
            'mixed bare return' => ['<?php function f(): mixed { return; }', $code, $typed('function', true)],
            'union with null bare return' => ['<?php function f(): int|null { return; }', $code, $typed('function', true)],
            'null bare return' => ['<?php function f(): null { return; }', $code, $typed('function', true)],
            'method bare return' => ['<?php class A { function f(): ?int { return; } }', $code, $typed('method', true)],
            'get hook bare return' => ['<?php class A { public int $x { get { return; } } }', $code, $typed('method', false)],
            'untyped get hook bare return' => ['<?php class A { public $x { get { return; } } }', null, null],
            'typed value return' => ['<?php function f(): int { return 1; }', null, null],
            'void uppercase null return' => ['<?php function f(): void { return NULL; }', $code, 'A void function must not return a value (did you mean "return;" instead of "return null;"?)'],
            'void qualified null return' => ['<?php function f(): void { return \null; }', $code, 'A void function must not return a value (did you mean "return;" instead of "return null;"?)'],
            'void qualified uppercase null return' => ['<?php function f(): void { return \NULL; }', $code, 'A void function must not return a value (did you mean "return;" instead of "return null;"?)'],
            'void relative null return' => ['<?php namespace N; function f(): void { return namespace\null; }', $code, 'A void function must not return a value'],
            'void arrow null' => ['<?php $f = fn(): void => null;', $code, 'A void function must not return a value (did you mean "return;" instead of "return null;"?)'],
            'void arrow in a method' => ['<?php class A { function f() { $g = fn(): void => 1; } }', $code, 'A void method must not return a value'],
            'void method null return' => ['<?php class A { function f(): void { return null; } }', $code, 'A void method must not return a value (did you mean "return;" instead of "return null;"?)'],
            'set hook null return' => ['<?php class A { public int $x { set { return null; } } }', $code, 'A void method must not return a value (did you mean "return;" instead of "return null;"?)'],
            'int generator' => ['<?php function f(): int { yield; }', $code, $generator('int')],
            'nullable generator' => ['<?php function f(): ?int { yield; }', $code, $generator('?int')],
            'union generator' => ['<?php function f(): int|string|null { yield; }', $code, $generator('string|int|null')],
            'class generator' => ['<?php function f(): array|stdClass { yield; }', $code, $generator('stdClass|array')],
            'static generator' => ['<?php class A { function f(): static { yield; } }', $code, $generator('static')],
            'namespaced Iterator generator' => ['<?php namespace N; function f(): Iterator { yield; }', $code, $generator('N\Iterator')],
            'arrow generator' => ['<?php $f = fn(): int => yield 1;', $code, $generator('int')],
            'get hook generator' => ['<?php class A { public int $x { get { yield; } } }', $code, $generator('int')],
            'set hook generator' => ['<?php class A { public int $x { set { yield; } } }', $code, $generator('void')],
            'generator type before the body' => ['<?php function f(): int { return; yield; }', $code, $generator('int')],
            'iterable generator' => ['<?php function f(): iterable { yield; }', null, null],
            'Traversable generator' => ['<?php function f(): Traversable { yield; }', null, null],
            'qualified Iterator generator' => ['<?php namespace N; function f(): \Iterator { yield; }', null, null],
            'imported Iterator generator' => ['<?php namespace N; use Iterator; function f(): Iterator { yield; }', null, null],
            'mixed generator' => ['<?php function f(): mixed { yield; }', null, null],
            'object generator' => ['<?php function f(): object { yield; }', null, null],
            'Generator union generator' => ['<?php function f(): ?Generator { yield; return; }', null, null],
            'intersection generator' => ['<?php function f(): Traversable&Countable { yield; }', null, null],
            'generator in a nested closure only' => ['<?php function f(): int { $g = function () { yield; }; return 1; }', null, null],
            'yield in file code' => ['<?php $x = yield 1;', $code, 'The "yield" expression can only be used inside a function'],
            'yield from in namespace code' => ['<?php namespace N; yield from [];', $code, 'The "yield" expression can only be used inside a function'],
            'yield from by-reference function' => ['<?php function &g() { yield from []; }', $code, 'Cannot use "yield from" inside a by-reference generator'],
            'yield from by-reference method' => ['<?php class A { function &g() { yield from []; } }', $code, 'Cannot use "yield from" inside a by-reference generator'],
            'yield from by-reference arrow' => ['<?php $f = fn&() => yield from [];', $code, 'Cannot use "yield from" inside a by-reference generator'],
            'yield from by-reference get hook' => ['<?php class A { public $x { &get { yield from []; } } }', $code, 'Cannot use "yield from" inside a by-reference generator'],
            'yield in by-reference generator' => ['<?php function &g() { yield 1; }', null, null],
        ]);

        // PHP 8.5 names `self` and `parent` after the classes it knows (knownRelativeNames()).
        foreach ([[PhpVersion::Php84, 'self', 'parent'], [PhpVersion::Php85, 'A', 'B'], [PhpVersion::Php86, 'A', 'B']] as [$target, $self, $parent]) {
            $this->assertTarget('<?php class A { function f(): self { yield; } }', $target, $code, $generator($self), 'self generator');
            $this->assertTarget('<?php class B {} class A extends B { function f(): parent { yield; } }', $target, $code, $generator($parent), 'parent generator');
        }

        // `?void` and `?never` are type errors Zend reports first; no return is checked against them.
        foreach (['<?php function f(): ?VOID { return; }', '<?php function f(): ?NEVER { return 1; }'] as $source) {
            $errors = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source)->diagnostics->errors();
            self::assertCount(1, $errors, $source);
            self::assertStringEndsWith('can only be used as a standalone type', $errors[0]->message, $source);
        }
    }

    #[Test]
    public function statementsAndDeclarationsAsZendCompilesThem(): void
    {
        $nested = 'Class declarations may not be nested';
        $static = static fn(string $name): string => "Duplicate declaration of static variable {$name}";
        $modifier = DiagnosticCode::INVALID_MEMBER_MODIFIER;
        $this->assertAllTargets([
            'try without catch or finally' => ['<?php try {}', DiagnosticCode::INVALID_CONTROL_FLOW, 'Cannot use try without catch or finally'],
            'try before its body' => ['<?php function f(): int { try { return; } }', DiagnosticCode::INVALID_CONTROL_FLOW, 'Cannot use try without catch or finally'],
            'try with finally only' => ['<?php try {} finally {}', null, null],
            'case in a class' => ['<?php class Foo { case Bar; }', DiagnosticCode::INVALID_ENUM_MEMBER, 'Case can only be used in enums'],
            'case in a trait' => ['<?php trait T { case B; }', DiagnosticCode::INVALID_ENUM_MEMBER, 'Case can only be used in enums'],
            'case in an interface' => ['<?php interface I { case B; }', DiagnosticCode::INVALID_ENUM_MEMBER, 'Case can only be used in enums'],
            'class in a method' => ['<?php class A { function f() { class B {} } }', DiagnosticCode::INVALID_SCRIPT_STRUCTURE, $nested],
            'interface in a closure of a method' => ['<?php class A { function f() { $c = function () { interface I {} }; } }', DiagnosticCode::INVALID_SCRIPT_STRUCTURE, $nested],
            'class in a method of an anonymous class' => ['<?php $o = new class { function f() { class B {} } };', DiagnosticCode::INVALID_SCRIPT_STRUCTURE, $nested],
            'class in a function of a method' => ['<?php class A { function f() { function g() { class B {} } } }', null, null],
            'anonymous class in a method' => ['<?php class A { function f() { $o = new class {}; } }', null, null],
            'class in a function' => ['<?php function f() { class B {} }', null, null],
            'custom assert' => ['<?php function assert() {}', DiagnosticCode::INVALID_SCRIPT_STRUCTURE, 'Defining a custom assert() function is not allowed, as the function has special semantics'],
            'namespaced custom assert' => ['<?php namespace N; function ASSERT() {}', DiagnosticCode::INVALID_SCRIPT_STRUCTURE, 'Defining a custom assert() function is not allowed, as the function has special semantics'],
            'assert method' => ['<?php class A { function assert() {} }', null, null],
            'static twice' => ['<?php function f() { static $a; static $a; }', DiagnosticCode::DUPLICATE_DECLARATION, $static('$a')],
            'static twice in one statement' => ['<?php function f() { static $a, $a; }', DiagnosticCode::DUPLICATE_DECLARATION, $static('$a')],
            'static in two branches' => ['<?php function f() { if (1) { static $a; } else { static $a; } }', DiagnosticCode::DUPLICATE_DECLARATION, $static('$a')],
            'static in two file namespaces' => ['<?php namespace A { static $x; } namespace B { static $x; }', DiagnosticCode::DUPLICATE_DECLARATION, $static('$x')],
            'static named as a closure use' => ['<?php function f() { $f = function () use (&$a, $b) { static $b; }; }', DiagnosticCode::DUPLICATE_DECLARATION, $static('$b')],
            'static in another case' => ['<?php function f() { static $a; static $A; }', null, null],
            'static in a nested closure' => ['<?php function f() { static $a; $g = function () { static $a; }; }', null, null],
            'use of the outer closure' => ['<?php $f = function () use ($a) { $g = function () { static $a; }; };', null, null],
            'final interface property' => ['<?php interface I { final public $p { get; } }', $modifier, 'Property in interface cannot be final'],
            'abstract interface property' => ['<?php interface I { public abstract $p { get; } }', $modifier, 'Property in interface cannot be explicitly abstract. All interface members are implicitly abstract'],
            'private interface property without hooks' => ['<?php interface I { private $p; }', $modifier, 'Property in interface cannot be protected or private'],
            'final private interface property' => ['<?php interface I { final private $p { get; } }', $modifier, 'Property cannot be both final and private'],
            'trait in an interface' => ['<?php trait T {} interface I { use T; }', DiagnosticCode::INVALID_SCRIPT_STRUCTURE, 'Cannot use traits inside of interfaces. T is used in I'],
            'qualified trait in a namespaced interface' => ['<?php namespace N; interface I { use \X\T, U { foo as static; } }', DiagnosticCode::INVALID_SCRIPT_STRUCTURE, 'Cannot use traits inside of interfaces. X\T is used in N\I'],
            'trait in an enum' => ['<?php enum E { use T; }', null, null],
            'static alias' => ['<?php class C { use T { foo as static; } }', $modifier, 'Cannot use "static" as method modifier in trait alias'],
            'abstract alias' => ['<?php class C { use T { T::foo as abstract; } }', $modifier, 'Cannot use "abstract" as method modifier in trait alias'],
            'static alias with a name' => ['<?php class C { use T { foo as public; foo as STATIC bar; } }', $modifier, 'Cannot use "static" as method modifier in trait alias'],
            'static then abstract alias' => ['<?php class C { use T { a as static; b as abstract; } }', $modifier, 'Cannot use "static" as method modifier in trait alias'],
            'alias named static' => ['<?php class C { use T { foo as public static; foo as final static; } }', null, null],
            'readonly alias' => ['<?php class C { use T { foo as readonly; } }', DiagnosticCode::INVALID_MODIFIER, 'Cannot use the readonly modifier on a method'],
            'set visibility alias' => ['<?php class C { use T { foo as private(set) bar; } }', DiagnosticCode::INVALID_MODIFIER, 'Cannot use the private(set) modifier on a method'],
        ]);

        // An alias's modifier prints back as written (PrettyPrinter).
        $ast = (new PhpParser())->parse('<?php class C { use T { T::foo as STATIC bar; } }')->ast;
        self::assertNotNull($ast);
        self::assertStringContainsString('T::foo as static bar;', (new PrettyPrinter())->print($ast));
    }

    #[Test]
    public function namesAndImportsAsZendCompilesThem(): void
    {
        $conflict = DiagnosticCode::IMPORT_CONFLICT;
        $inUse = static fn(string $use): string => "Cannot use {$use} because the name is already in use";
        $import = static fn(string $what): string => "Cannot redeclare {$what} (previously declared as local import)";
        $this->assertAllTargets([
            'class then import' => ['<?php class Foo {} use A\B as Foo;', $conflict, $inUse('A\B as Foo')],
            'namespaced class then import' => ['<?php namespace Foo; class Ex {} use Blah\Ex;', $conflict, $inUse('Blah\Ex as Ex')],
            'class then its own import' => ['<?php namespace Foo; class Ex {} use foo\EX;', null, null],
            'late-bound class then import' => ['<?php class B extends A {} class A {} use Foo\B;', $conflict, $inUse('Foo\B as B')],
            'interface then import' => ['<?php interface I {} use X\I;', $conflict, $inUse('X\I as I')],
            'import then class' => ['<?php use A\B as Foo; class FOO {}', $conflict, $import('class FOO')],
            'import then namespaced enum' => ['<?php namespace N; use M\Foo; enum Foo {}', $conflict, $import('class N\Foo')],
            'own import then class' => ['<?php namespace N; use N\Foo; class Foo {}', null, null],
            'import in another section' => ['<?php namespace N { use M\Foo; } namespace N { class Foo {} }', null, null],
            'class in another section' => ['<?php namespace N { class Foo {} } namespace N { use M\Foo; }', null, null],
            'class import twice' => ['<?php use A\B; use A\B;', $conflict, $inUse('A\B as B')],
            'group import twice' => ['<?php use Foo\{A, B as A};', $conflict, $inUse('Foo\B as A')],
            'function import then function' => ['<?php use function foo\bar; function BAR() {}', $conflict, $import('function BAR()')],
            'function import then namespaced function' => ['<?php namespace N; use function M\bar; function bar() {}', $conflict, $import('function N\bar()')],
            'function then function import' => ['<?php function bar() {} use function foo\BAR;', $conflict, $inUse('function foo\BAR as BAR')],
            'conditional function then import' => ['<?php if (0) { function foo() {} } use function bar\foo;', $conflict, $inUse('function bar\foo as foo')],
            'function in a function then import' => ['<?php function f() { function foo() {} } use function bar\foo;', $conflict, $inUse('function bar\foo as foo')],
            'function import twice' => ['<?php use function foo\bar; use function foo\BAR;', $conflict, $inUse('function foo\BAR as BAR')],
            'function import in upper case twice' => ['<?php use function foo\BAR; use function foo\bar;', $conflict, $inUse('function foo\bar as bar')],
            'function import in upper case then function' => ['<?php use function foo\BAR; function bar() {}', $conflict, $import('function bar()')],
            'function and class then function import' => ['<?php function foo() {} class foo {} use function bar\foo;', $conflict, $inUse('function bar\foo as foo')],
            'function and const then function import' => ['<?php function foo() {} const foo = 1; use function bar\foo;', $conflict, $inUse('function bar\foo as foo')],
            'const then class import' => ['<?php const foo = 1; use X\foo;', null, null],
            'function then class import' => ['<?php function f() {} use X\f;', null, null],
            'const import then const' => ['<?php use const foo\bar; const bar = 42;', $conflict, 'Cannot declare const bar because the name is already in use'],
            'const import then const in another case' => ['<?php use const foo\bar; const BAR = 42;', null, null],
            'namespaced const import then const' => ['<?php namespace N; use const M\BAR; const BAR = 1;', $conflict, 'Cannot declare const N\BAR because the name is already in use'],
            'const then const import' => ['<?php const bar = 42; use const foo\bar;', $conflict, $inUse('const foo\bar as bar')],
            'const in a lower-case namespace then import' => ['<?php namespace n; const bar = 42; use const foo\bar;', $conflict, $inUse('const foo\bar as bar')],
            // Zend keys a constant as declared but looks an import up in lower case.
            'const in a namespace in upper case then import' => ['<?php namespace N; const bar = 42; use const foo\bar;', null, null],
            'const import twice in another case' => ['<?php use const foo\baz, bar\BAZ;', null, null],
            'reserved class alias' => ['<?php use X as self;', DiagnosticCode::INVALID_CLASS_NAME, "Cannot use X as self because 'self' is a special class name"],
            'reserved last part' => ['<?php use Foo\Int;', DiagnosticCode::INVALID_CLASS_NAME, "Cannot use Foo\\Int as Int because 'Int' is a special class name"],
            'reserved group item' => ['<?php use Foo\{Bar, Self};', DiagnosticCode::INVALID_CLASS_NAME, "Cannot use Foo\\Self as Self because 'Self' is a special class name"],
            'reserved function alias' => ['<?php use function X as int;', null, null],
            'reserved const alias' => ['<?php use const X as null;', null, null],
            'reserved function group items' => ['<?php use function Foo\{int, self};', null, null],
            'namespace named namespace' => ['<?php namespace NAMEspace;', DiagnosticCode::INVALID_SCRIPT_STRUCTURE, "Cannot use 'NAMEspace' as namespace name"],
            'constant named null' => ['<?php namespace foo; const NULL = 1;', DiagnosticCode::DUPLICATE_DECLARATION, "Cannot redeclare constant 'NULL'"],
            'second constant named true' => ['<?php const a = 1, true = 2;', DiagnosticCode::DUPLICATE_DECLARATION, "Cannot redeclare constant 'true'"],
            '__autoload' => ['<?php function __AUTOLOAD() {}', DiagnosticCode::INVALID_SCRIPT_STRUCTURE, '__autoload() is no longer supported, use spl_autoload_register() instead'],
            'namespaced __autoload' => ['<?php namespace N; function __autoload() {}', null, null],
            'function twice' => ["<?php function f() {}\nfunction F() {}", DiagnosticCode::DUPLICATE_DECLARATION, 'Cannot redeclare function F() (previously declared on line 1)'],
            'function in two sections of a namespace' => ['<?php namespace A { function f() {} } namespace A { function f() {} }', DiagnosticCode::DUPLICATE_DECLARATION, 'Cannot redeclare function A\f() (previously declared on line 1)'],
            'function in a top-level block' => ['<?php { function f() {} } function f() {}', DiagnosticCode::DUPLICATE_DECLARATION, 'Cannot redeclare function f() (previously declared on line 1)'],
            'function in a declare block' => ['<?php declare(ticks=1) { function f() {} } function f() {}', null, null],
            'function in a condition' => ['<?php function f() {} if (1) { function f() {} }', null, null],
            'function in two namespaces' => ['<?php namespace A; function f() {} namespace B; function f() {}', null, null],
        ]);

        // Zend binds a top-level function once it has compiled its body; the
        // first one stays bound. Each constant is checked, after a reserved name too.
        $messages = static fn(string $source): array => array_map(
            static fn($d): string => $d->message,
            (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source)->diagnostics->errors(),
        );
        self::assertSame(['A function with return type must return a value', 'Cannot redeclare function f() (previously declared on line 1)'], $messages('<?php function f() {} function f(): int { return; }'));
        self::assertSame(['Cannot redeclare function f() (previously declared on line 1)', 'Cannot redeclare function f() (previously declared on line 1)'], $messages("<?php function f() {}\nfunction f() {}\nfunction f() {}"));
        self::assertSame(["Cannot redeclare constant 'true'", 'Cannot declare const b because the name is already in use'], $messages('<?php use const X\b; const true = 1, b = 2;'));
    }

    /**
     * Messages Zend words its own way: a ternary chain by its shape, a
     * catch of `static`, `self` or `parent`, a class constant or enum case
     * named `class` after the case's value checks, `array()` in a
     * destructuring, a namespace without braces in a braced one, the
     * removed `(real)` cast, and an enum's backing type as Zend prints
     * types. Each agrees with `php -l` 8.4.
     */
    #[Test]
    public function messagesAsZendWordsThem(): void
    {
        foreach ([
            '<?php $a ? 1 : 2 ? 3 : 4;' => 'Unparenthesized `a ? b : c ? d : e` is not supported. Use either `(a ? b : c) ? d : e` or `a ? b : (c ? d : e)`',
            '<?php $a ? 1 : 2 ?: 4;' => 'Unparenthesized `a ? b : c ?: d` is not supported. Use either `(a ? b : c) ?: d` or `a ? b : (c ?: d)`',
            '<?php $a ?: 1 ? 3 : 4;' => 'Unparenthesized `a ?: b ? c : d` is not supported. Use either `(a ?: b) ? c : d` or `a ?: (b ? c : d)`',
            '<?php $a ?: 1 ?: 4;' => null,
            '<?php ($a ? 1 : 2) ? 3 : 4;' => null,
            '<?php [$a, array($b)] = [1];' => 'Cannot assign to array(), use [] instead',
            '<?php [[array($a)]] = [1];' => 'Cannot assign to array(), use [] instead',
            '<?php [array($a)] = [1];' => 'Cannot assign to array(), use [] instead',
            '<?php class A { const class = 1; const class = 2; }' => 'A class constant must not be called \'class\'; it is reserved for class name fetching',
            '<?php class Obj { const A = 1, class = 2; }' => 'A class constant must not be called \'class\'; it is reserved for class name fetching',
            '<?php class Obj { const CLASS = 1; }' => 'A class constant must not be called \'class\'; it is reserved for class name fetching',
            '<?php enum E { case A; case A = 1; }' => 'Case A of non-backed enum E must not have a value',
            '<?php enum E { case CLASS = 1; }' => 'Case CLASS of non-backed enum E must not have a value',
            '<?php enum E { case Class = 1; }' => 'Case Class of non-backed enum E must not have a value',
            '<?php enum E { case class; }' => 'A class constant must not be called \'class\'; it is reserved for class name fetching',
            '<?php enum E: (A&B)|int {}' => 'Enum backing type must be int or string, (A&B)|int given',
            '<?php enum E: ?Foo {}' => 'Enum backing type must be int or string, ?Foo given',
            '<?php enum E: ?int {}' => 'Enum backing type must be int or string, ?int given',
            '<?php enum E: A&B {}' => 'Enum backing type must be int or string, A&B given',
            '<?php enum E: Foo|int {}' => 'Enum backing type must be int or string, Foo|int given',
            '<?php enum E: float {}' => 'Enum backing type must be int or string, float given',
            '<?php enum E: int { case A = 1; case A = 2; }' => 'Cannot redefine class constant E::A',
            '<?php enum E: int|Foo|null {}' => 'Enum backing type must be int or string, Foo|int|null given',
            '<?php enum E: int|float|string {}' => 'Enum backing type must be int or string, string|int|float given',
            '<?php enum E: int|null {}' => 'Enum backing type must be int or string, ?int given',
            '<?php enum E: iterable {}' => 'Enum backing type must be int or string, Traversable|array given',
            '<?php enum E: iterable|int {}' => 'Enum backing type must be int or string, Traversable|array|int given',
            '<?php enum E: mixed {}' => 'Enum backing type must be int or string, mixed given',
            '<?php enum E: never {}' => 'Enum backing type must be int or string, never given',
            '<?php enum E: string|int {}' => 'Enum backing type must be int or string, string|int given',
            '<?php enum E: true {}' => 'Enum backing type must be int or string, true given',
            '<?php interface I { const class = 1; }' => 'A class constant must not be called \'class\'; it is reserved for class name fetching',
            '<?php interface I { private const class = 1; }' => 'Access type for interface constant I::class must be public',
            '<?php list(array($a)) = [1];' => 'Cannot assign to array(), use [] instead',
            '<?php namespace A {} namespace B;' => 'Cannot mix bracketed namespace declarations with unbracketed namespace declarations',
            '<?php namespace A; namespace B {}' => 'Cannot mix bracketed namespace declarations with unbracketed namespace declarations',
            '<?php namespace foo { namespace bar {} }' => 'Namespace declarations cannot be nested',
            '<?php namespace foo { namespace oops; }' => 'Cannot mix bracketed namespace declarations with unbracketed namespace declarations',
            '<?php try {} catch (A|static $e) {}' => 'Bad class name in the catch statement',
            '<?php try {} catch (parent $e) {}' => 'Bad class name in the catch statement',
            '<?php try {} catch (self $e) {}' => 'Bad class name in the catch statement',
            '<?php var_dump(( REAL ) 42);' => 'The (real) cast has been removed, use (float) instead',
            '<?php var_dump((real) 42);' => 'The (real) cast has been removed, use (float) instead',
            '<?php enum E { case Class; }' => 'A class constant must not be called \'class\'; it is reserved for class name fetching',
            '<?php class A { const CLASS = 1; const CLASS = 2; }' => 'A class constant must not be called \'class\'; it is reserved for class name fetching',
            '<?php enum E: INT|String {}' => 'Enum backing type must be int or string, string|int given',
            '<?php enum E: \\Foo {}' => 'Enum backing type must be int or string, Foo given',
            '<?php enum E: \\A&\\B {}' => 'Enum backing type must be int or string, A&B given',
            '<?php class bool {}' => 'Cannot use "bool" as a class name as it is reserved',
            '<?php class self {}' => 'Cannot use "self" as a class name as it is reserved',
            '<?php class parent {}' => 'Cannot use "parent" as a class name as it is reserved',
            '<?php trait self {}' => 'Cannot use "self" as a trait name as it is reserved',
            '<?php enum bool {}' => 'Cannot use "bool" as an enum name as it is reserved',
            '<?php interface bool {}' => 'Cannot use "bool" as an interface name as it is reserved',
            '<?php class int {}' => 'Cannot use "int" as a class name as it is reserved',
            '<?php class Mixed {}' => 'Cannot use "Mixed" as a class name as it is reserved',
            '<?php class null {}' => 'Cannot use "null" as a class name as it is reserved',
            '<?php class TRUE {}' => 'Cannot use "TRUE" as a class name as it is reserved',
            '<?php class iterable {}' => 'Cannot use "iterable" as a class name as it is reserved',
            '<?php class object {}' => 'Cannot use "object" as a class name as it is reserved',
            '<?php class never {}' => 'Cannot use "never" as a class name as it is reserved',
            '<?php class void {}' => 'Cannot use "void" as a class name as it is reserved',
            '<?php class test extends parent {}' => 'Cannot use "parent" as class name, as it is reserved',
            '<?php class Foo extends static {}' => 'Cannot use "static" as class name, as it is reserved',
            '<?php class A implements self {}' => 'Cannot use "self" as interface name, as it is reserved',
            '<?php interface I extends static {}' => 'Cannot use "static" as interface name, as it is reserved',
            '<?php interface I extends parent {}' => 'Cannot use "parent" as interface name, as it is reserved',
            '<?php enum E implements self {}' => 'Cannot use "self" as interface name, as it is reserved',
            '<?php class A { use static; }' => 'Cannot use "static" as trait name, as it is reserved',
            '<?php class A { use T { static::foo insteadof T; } }' => 'Cannot use "static" as trait name, as it is reserved',
            '<?php class A { use T { T::foo insteadof static; } }' => 'Cannot use "static" as trait name, as it is reserved',
            '<?php class A { use T { self::foo as bar; } }' => 'Cannot use "self" as trait name, as it is reserved',
            '<?php class A extends SELF {}' => 'Cannot use "SELF" as class name, as it is reserved',
            '<?php try {} catch (Self $e) {}' => 'Bad class name in the catch statement',
        ] as $source => $message) {
            foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $target) {
                $errors = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source, new ParseConfig(targetVersion: $target))->diagnostics->errors();
                self::assertSame($message, $errors === [] ? null : $errors[0]->message, $target->name . ': ' . $source);
            }
        }

        // The lexer's error covers the whole cast, as Zend's token does.
        $errors = (new PhpParser())->parse('<?php var_dump(( real ) 42);')->diagnostics->errors();
        self::assertSame([15, 23], [$errors[0]->span->startOffset, $errors[0]->span->endOffset]);
    }

    /**
     * Zend's order where a destructuring or an array literal holds errors:
     * a destructuring's value before its list, the value of one with a `&`
     * element before anything, nothing inside an element an enclosing
     * destructuring refuses, and an array literal's constant evaluation
     * (zend_try_ct_eval_array()) before its elements. Each first message
     * agrees with `php -l` 8.4.
     */
    #[Test]
    public function destructuringsAndArrayLiteralsInZendsOrder(): void
    {
        $first = static function (string $source, PhpVersion $target): ?string {
            $errors = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source, new ParseConfig(targetVersion: $target))->diagnostics->errors();

            return $errors === [] ? null : $errors[0]->message;
        };

        foreach ([
            '<?php [[&$y] = y] = y;' => 'Assignments can only happen to writable values',
            '<?php [[&$y] = y];' => 'Cannot assign reference to non referenceable value',
            '<?php [[[&$y] = y]] = z;' => 'Assignments can only happen to writable values',
            '<?php list(&$GLOBALS) = [1];' => 'Cannot assign reference to non referenceable value',
            '<?php [&$a, 1] = 42;' => 'Cannot assign reference to non referenceable value',
            '<?php [, "a" => $b] = [1, "a" => 2];' => 'Cannot use empty array entries in keyed array assignment',
            '<?php ["a" => $b, , ] = [1];' => 'Cannot use empty array entries in keyed array assignment',
            '<?php [$a[[&$y] = y]] = z;' => 'Cannot assign reference to non referenceable value',
            '<?php [1] = [[&$y] = y];' => 'Cannot assign reference to non referenceable value',
            '<?php [&$a] = f([1] = 2);' => 'Assignments can only happen to writable values',
            '<?php [[1] = z] = y;' => 'Assignments can only happen to writable values',
            '<?php [[&$y] = y, $x[]];' => 'Cannot use [] for reading',
            '<?php [$GLOBALS[]];' => 'Cannot use [] for reading',
            '<?php [1 + $GLOBALS[]];' => 'Cannot use [] for reading',
            '<?php $a = [[$GLOBALS[]]];' => 'Cannot use [] for reading',
            '<?php [&$GLOBALS[]];' => 'Cannot use [] for reading',
            '<?php [...$GLOBALS[]];' => 'Cannot use [] for reading',
            '<?php $a = [true ? 1 : $x[]];' => null,
            '<?php $a = [false ? $x[] : 1];' => null,
            '<?php $a = [$c ? $x[] : 1];' => 'Cannot use [] for reading',
            '<?php $a = [1 ?: $x[]];' => null,
            '<?php $a = [0 ?: $x[]];' => 'Cannot use [] for reading',
            '<?php foreach ($a as [$x[]]) {}' => null,
            '<?php [$y = $GLOBALS[]];' => 'Cannot append to $GLOBALS',
            '<?php [f($GLOBALS[])];' => 'Cannot append to $GLOBALS',
            '<?php [$x[] ?? 1];' => 'Cannot use [] for reading',
            '<?php $a = [$x[]->p];' => 'Cannot use [] for reading',
            '<?php $a = [(int) $x[]];' => 'Cannot use [] for reading',
            '<?php $a = [!$x[]];' => 'Cannot use [] for reading',
            '<?php $a = [$b[$x[]]];' => 'Cannot use [] for reading',
            '<?php $a = [$x[] => 1];' => 'Cannot use [] for reading',
            '<?php false && [$x[]];' => null,
            '<?php f([1] = 2, $GLOBALS[]);' => 'Assignments can only happen to writable values',
            '<?php [$GLOBALS[][0]];' => 'Cannot use [] for reading',
            '<?php [$b[$GLOBALS[]]];' => 'Cannot use [] for reading',
            '<?php [!$GLOBALS[]];' => 'Cannot use [] for reading',
            '<?php [@$GLOBALS[]];' => 'Cannot append to $GLOBALS',
            '<?php [$GLOBALS[] ?? 1];' => 'Cannot use [] for reading',
            '<?php [$a ?? $GLOBALS[]];' => 'Cannot use [] for reading',
            '<?php [$GLOBALS[]->p];' => 'Cannot use [] for reading',
            '<?php [$a->{$GLOBALS[]}];' => 'Cannot use [] for reading',
            '<?php [new ($GLOBALS[])];' => 'Cannot use [] for reading',
            '<?php [new A(true ? 1 : $x[])];' => null,
            '<?php [new A(1, true ? 1 : $x[])];' => null,
            '<?php [new A(a: true ? 1 : $x[])];' => null,
            '<?php [new A(...(true ? [1] : $x[]))];' => 'Cannot use [] for reading',
            '<?php [($GLOBALS[])::C];' => 'Cannot use [] for reading',
            '<?php [A::{$GLOBALS[]}];' => 'Cannot use [] for reading',
            '<?php [($GLOBALS[])::$p];' => 'Cannot append to $GLOBALS',
            '<?php [($GLOBALS[])::class];' => 'Cannot append to $GLOBALS',
            '<?php [$GLOBALS[] + 1];' => 'Cannot use [] for reading',
            '<?php [$GLOBALS[] instanceof A];' => 'Cannot append to $GLOBALS',
            '<?php [$GLOBALS[] ? 1 : 2];' => 'Cannot use [] for reading',
            '<?php [$c ? $GLOBALS[] : 1];' => 'Cannot use [] for reading',
            '<?php [$c ? 1 : $GLOBALS[]];' => 'Cannot use [] for reading',
            '<?php [true ? $GLOBALS[] : 1];' => 'Cannot use [] for reading',
            '<?php [($GLOBALS[])];' => 'Cannot use [] for reading',
            '<?php [fn() => [&$a] = 1];' => 'Cannot assign reference to non referenceable value',
            '<?php $a = [true ? 1 : [&$b] = 1];' => null,
            '<?php $a = [false ? [&$b] = 1 : 1];' => null,
            '<?php ($GLOBALS[])::C;' => 'Cannot use [] for reading',
            '<?php ($GLOBALS[])::m();' => 'Cannot append to $GLOBALS',
            '<?php A::{$GLOBALS[]};' => 'Cannot use [] for reading',
            '<?php (1 + $GLOBALS[])::C;' => 'Cannot use [] for reading',
            '<?php f(A::{$GLOBALS[]});' => 'Cannot use [] for reading',
            '<?php (true ? A::class : $x[])::C;' => null,
        ] as $source => $message) {
            foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $target) {
                self::assertSame($message, $first($source, $target), $target->name . ': ' . $source);
            }
        }

        // Every error, once, in order: a held error comes out once, and an evaluated append is read once.
        $all = static fn(string $source): array => array_map(
            static fn($error): string => $error->message,
            (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source, new ParseConfig(targetVersion: PhpVersion::Php85))->diagnostics->errors(),
        );
        $writable = 'Assignments can only happen to writable values';
        $referenceable = 'Cannot assign reference to non referenceable value';
        self::assertSame([$writable, $referenceable], $all('<?php [[1] = z, [&$a] = 42];'));
        self::assertSame([$writable, 'Cannot mix keyed and unkeyed array entries in assignments', $referenceable], $all('<?php [[1] = z, ["a" => $b, $c] = z, [&$a] = 42];'));
        self::assertSame([$referenceable, '$GLOBALS can only be modified using the $GLOBALS[$name] = $value syntax'], $all('<?php list(&$GLOBALS) = [1];'));
        self::assertSame([$referenceable], $all('<?php [[&$y] = y];'));
        self::assertSame(['Cannot use [] for reading'], $all('<?php [$x[], $y[]];'));
        self::assertSame(['Cannot use [] for reading'], $all('<?php [$GLOBALS[]];'));
        self::assertSame([$referenceable, '$GLOBALS can only be modified using the $GLOBALS[$name] = $value syntax', $writable], $all('<?php [&$GLOBALS, 1] = [1];'));
        self::assertSame([$writable, $writable], $all('<?php [fn() => [[1] = z, [2] = z]];'));
        self::assertSame([$referenceable], $all('<?php foreach ($a as [$b[[&$y] = y]]) {} $c[] = 1;'));
        // PHP 8.4 does not evaluate through a cast and says "Cannot append to $GLOBALS"; 8.5 and 8.6 do.
        self::assertSame(['Cannot use [] for reading'], $all('<?php [(int) $GLOBALS[]];'));
        self::assertSame(['Cannot append to $GLOBALS'], $all('<?php ($GLOBALS[])::CLASS;'));
    }

    /**
     * The values FoldedScalar folds, pinned where a value changes Zend's
     * verdict: the type of a quotient, an overflow into a float, a zero
     * divisor or a `%` operand no integer holds, which Zend leaves to run
     * time. Each source agrees with `php -l` 8.4.
     */
    #[Test]
    public function foldedScalarsAsZendFoldsThem(): void
    {
        $name = DiagnosticCode::INVALID_CLASS_NAME;
        $int = 'Cannot use "::class" on int';
        $float = 'Cannot use "::class" on float';
        $string = 'Cannot use "::class" on string';
        $this->assertAllTargets([
            'joined number and literal' => ['<?php (-1 . 2)::class;', $name, $string],
            'joined number and variable' => ['<?php (-1 . $x)::class;', null, null],
            'joined false and number' => ['<?php (false . -1)::class;', $name, $string],
            'joined number as a class' => ['<?php (-1 . 2)::C;', null, null],
            'negated variable' => ['<?php (-$x)::class;', null, null],
            'positive variable' => ['<?php (+$x)::class;', null, null],
            'negated line' => ['<?php (-__LINE__)::class;', $name, $int],
            'negated string' => ["<?php (-'a')::class;", null, null],
            'inverted fraction' => ['<?php (~1.5)::class;', null, null],
            'sum with a variable' => ['<?php (1 + $x)::class;', null, null],
            'difference' => ['<?php (2 - 1)::class;', $name, $int],
            'product' => ['<?php (2 * 3)::class;', $name, $int],
            'quotient' => ['<?php (1 / 2)::class;', $name, $float],
            'division by zero' => ['<?php (1 / 0)::class;', null, null],
            'division by a float zero' => ['<?php (1 / 0.0)::class;', null, null],
            'division by a negated sum' => ['<?php (1 / (-1 + 1))::class;', null, null],
            'division by a remainder of zero' => ['<?php (1 / (5 % 5))::class;', null, null],
            'integer overflow of a sum' => ['<?php (9223372036854775807 + 1)::class;', $name, $float],
            'integer overflow of a difference' => ['<?php (-9223372036854775807 - 2)::class;', $name, $float],
            'float sum' => ['<?php (1.5 + 1)::class;', $name, $float],
            'float difference' => ['<?php (1.5 - 1)::class;', $name, $float],
            'float quotient' => ['<?php (1.5 / 2)::class;', $name, $float],
            'division by a float sum of zero' => ['<?php (1 / (0.5 + -0.5))::class;', null, null],
            'division by a float difference of zero' => ['<?php (1 / (0.5 - 0.5))::class;', null, null],
            'division by a float product of zero' => ['<?php (1 / (0.5 * 0.0))::class;', null, null],
            'shift by a negative number' => ['<?php (1 << -1)::class;', null, null],
            'float shift by a negative number' => ['<?php (1.5 << -1)::class;', null, null],
            'remainder by zero' => ['<?php (1 % 0)::class;', null, null],
            'remainder by a float zero' => ['<?php (1 % 0.0)::class;', null, null],
            'remainder by minus one' => ['<?php (1 % -1)::class;', $name, $int],
            'remainder of the largest integer' => ['<?php (9223372036854775807 % 2)::class;', $name, $int],
            'remainder of an integral float' => ['<?php (4.0 % 3)::class;', $name, $int],
            'remainder of a fraction' => ['<?php (1.5 % 2)::class;', null, null],
            'remainder by a float quotient' => ['<?php (1 % (1.0 / 2.0))::class;', null, null],
            'zero' => ['<?php (1 / (0 + 0))::class;', null, null],
            'remainder of the smallest integer as a float' => ['<?php (-9223372036854775808 % 2)::class;', $name, $int],
            'remainder of a float past the integers' => ['<?php (9223372036854775808 % 2)::class;', null, null],
            'remainder of a float far past the integers' => ['<?php (1e19 % 2)::class;', null, null],
            'float with a separator' => ['<?php (1 / 0_1.0)::class;', $name, $float],
            'integer with a separator' => ['<?php (-1_0)::class;', $name, $int],
            'decimal past the integers' => ['<?php (-9223372036854775808)::class;', $name, $float],
            'hexadecimal' => ['<?php (32 / 0x10)::class;', $name, $int],
            'upper-case hexadecimal' => ['<?php (32 / 0X10)::class;', $name, $int],
            'binary' => ['<?php (4 / 0b10)::class;', $name, $int],
            'explicit octal' => ['<?php (16 / 0o10)::class;', $name, $int],
            'octal' => ['<?php (16 / 010)::class;', $name, $int],
            'upper-case ::class' => ['<?php (-1)::CLASS;', $name, $int],
            'class and method name both folded' => ['<?php (1+1)::{1+1}();', $name, 'Illegal class name'],
            'unpacked false' => ['<?php $a = [...false];', DiagnosticCode::UNEXPECTED_TOKEN, 'Only arrays and Traversables can be unpacked, false given'],
        ]);

        // Zend stops at its first error: the class, then the name.
        foreach (['<?php (1+1)::{1+1}();', '<?php (true)::C;', '<?php (true)::class;'] as $source) {
            $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source, new ParseConfig(targetVersion: PhpVersion::Php85));
            self::assertCount(1, $result->diagnostics->errors(), $source);
        }
    }

    #[Test]
    public function writesAndFoldedOperandsAsZendCompilesThem(): void
    {
        $write = DiagnosticCode::INVALID_ASSIGNMENT_TARGET;
        $name = DiagnosticCode::INVALID_CLASS_NAME;
        $order = DiagnosticCode::INVALID_ARGUMENT_ORDER;
        $referenceable = 'Cannot assign reference to non referenceable value';
        $nullsafe = 'Cannot take reference of a nullsafe chain';
        $this->assertAllTargets([
            '$GLOBALS append' => ['<?php $GLOBALS[] = 1;', $write, 'Cannot append to $GLOBALS'],
            '$GLOBALS append read' => ['<?php echo $GLOBALS[];', $write, 'Cannot append to $GLOBALS'],
            '$GLOBALS append in an uncompiled operand' => ['<?php false && $GLOBALS[];', null, null],
            '$GLOBALS offset append' => ['<?php $GLOBALS[\'a\'][] = 1;', null, null],
            'list reference to a value' => ['<?php list(&$foo) = [42];', $write, $referenceable],
            'nested list reference to a constant' => ['<?php [$a, [&$b]] = FOO;', $write, $referenceable],
            'list reference to new' => ['<?php [&$a] = new A;', $write, $referenceable],
            'list reference to a nullsafe chain' => ['<?php [&$y] = $y->y?->y;', $write, $nullsafe],
            'list reference to a nullsafe call' => ['<?php [&$a] = $b?->c();', $write, $nullsafe],
            'list reference to a call' => ['<?php [&$a] = f();', null, null],
            'list reference to a static property' => ['<?php [&$a] = A::$b;', null, null],
            'list reference to a parenthesized variable' => ['<?php [&$a] = ($b);', null, null],
            'list reference to an append' => ['<?php [&$a] = $b[];', null, null],
            'list without a reference to a value' => ['<?php [$a] = [1];', null, null],
            'method name integer' => ['<?php $c->{0}();', $name, 'Method name must be a string'],
            'static method name null' => ['<?php C::{null}();', $name, 'Method name must be a string'],
            'method name sum' => ['<?php $c->{1 + 1}();', $name, 'Method name must be a string'],
            'method name of joined literals' => ['<?php $c->{\'a\' . 1}();', null, null],
            'method name division by zero' => ['<?php $c->{1 / 0}();', null, null],
            'method name in an uncompiled operand' => ['<?php false && $c->{0}();', null, null],
            'class of a sum ::class' => ['<?php (1 + 1)::class;', $name, 'Cannot use "::class" on int'],
            'class of a product ::class' => ['<?php (1.5 * 2)::class;', $name, 'Cannot use "::class" on float'],
            'class of a remainder ::class' => ['<?php (5 % 3)::class;', $name, 'Cannot use "::class" on int'],
            'class of an exact division ::class' => ['<?php (4 / 2)::class;', $name, 'Cannot use "::class" on int'],
            'class of true ::class' => ['<?php (true)::class;', $name, 'Cannot use "::class" on true'],
            'class of a qualified null ::class' => ['<?php (\\NULL)::class;', $name, 'Cannot use "::class" on null'],
            'class of a negative zero' => ['<?php (-0)::$p;', $name, 'Illegal class name'],
            'class of a big sum' => ['<?php (9223372036854775807 + 1)::C;', $name, 'Illegal class name'],
            'class of joined literals ::class' => ["<?php ('a' . 'b')::class;", null, null],
            'class of a fractional remainder' => ['<?php (4.5 % 3)::class;', null, null],
            'constant class of a negative number' => ['<?php const X = (-1)::C;', DiagnosticCode::INVALID_CONSTANT_EXPRESSION, 'Illegal class name'],
            'unpacked integer' => ['<?php var_dump([...42]);', DiagnosticCode::UNEXPECTED_TOKEN, 'Only arrays and Traversables can be unpacked, int given'],
            'unpacked hexadecimal beyond the integers' => ['<?php var_dump([...0x7FFFFFFFFFFFFFFFF]);', DiagnosticCode::UNEXPECTED_TOKEN, 'Only arrays and Traversables can be unpacked, float given'],
            'unpacked null in a constant' => ['<?php const X = [1, ...null];', DiagnosticCode::UNEXPECTED_TOKEN, 'Only arrays and Traversables can be unpacked, null given'],
            'unpacked integer after a variable' => ['<?php var_dump([...$a, ...42]);', null, null],
            'unpacked arrays' => ['<?php var_dump([...[1], ...[2]]);', null, null],
            'positional argument after unpacking' => ['<?php f(...$a, 1);', $order, 'Cannot use positional argument after argument unpacking'],
            'positional argument after unpacking and a named one' => ['<?php f(...$a, b: 1, 2);', $order, 'Cannot use positional argument after argument unpacking'],
            'attribute named argument twice' => ['<?php #[A(a: 1, a: 2)] class T {}', $order, 'Duplicate named parameter $a'],
            'attribute named arguments in two cases' => ['<?php #[A(a: 1, A: 2)] class T {}', null, null],
            'call named argument twice' => ['<?php f(a: 1, a: 2);', null, null],
            'list reference to a static call' => ['<?php [&$a] = A::f();', null, null],
            'list reference to a sum' => ['<?php [&$a] = $b + $c;', $write, $referenceable],
            'constant class named true' => ['<?php const X = \\true::C;', null, null],
            'closing tag in a declare block' => ['<?php declare(ticks=1) { ?><?php } declare(strict_types=1);', null, null],
            'isset of a $GLOBALS append' => ['<?php isset($GLOBALS[]);', $write, 'Cannot use [] for reading'],
            'empty of a $GLOBALS append' => ['<?php empty($GLOBALS[]);', $write, 'Cannot use [] for reading'],
            'isset under a $GLOBALS append' => ['<?php isset($GLOBALS[][0]);', $write, 'Cannot append to $GLOBALS'],
            'unset of a $GLOBALS append' => ['<?php unset($GLOBALS[]);', $write, 'Cannot use [] for unsetting'],
            'unset under a $GLOBALS append' => ['<?php unset($GLOBALS[][0]);', $write, 'Cannot append to $GLOBALS'],
            '$GLOBALS append as an argument' => ['<?php f($GLOBALS[]);', $write, 'Cannot append to $GLOBALS'],
            '$GLOBALS append as a named argument' => ['<?php f(a: $GLOBALS[]);', $write, 'Cannot append to $GLOBALS'],
            '$GLOBALS append under a written property' => ['<?php $GLOBALS[]->p = 1;', $write, 'Cannot append to $GLOBALS'],
            'coalescing assignment to a $GLOBALS append' => ['<?php $GLOBALS[] ??= 1;', $write, 'Cannot append to $GLOBALS'],
            'append to a function bound before' => ['<?php function test($a) {} test($arr[]);', $write, 'Cannot use [] for reading'],
            'append by name to a function bound before' => ['<?php function test($a) {} test(a: $arr[]);', $write, 'Cannot use [] for reading'],
            'append beyond the parameters' => ['<?php function test($a) {} test(1, $arr[]);', $write, 'Cannot use [] for reading'],
            'append under a property' => ['<?php function test($a) {} test($arr[]->p);', $write, 'Cannot use [] for reading'],
            'append qualified in a namespace' => ['<?php namespace N; function test($a) {} \\N\\test($arr[]);', $write, 'Cannot use [] for reading'],
            'append to an imported function' => ['<?php use function test as t; function test($a) {} t($arr[]);', $write, 'Cannot use [] for reading'],
            'append to an imported function in upper case' => ['<?php use function test as T; function test($a) {} T($arr[]);', $write, 'Cannot use [] for reading'],
            'append relative to the namespace' => ['<?php namespace N; function test($a) {} namespace\\test($arr[]);', $write, 'Cannot use [] for reading'],
            'append qualified by a namespace named like the keyword' => ['<?php namespace N\\namespaceX { function test($a) {} } namespace N { namespaceX\\test($arr[]); }', $write, 'Cannot use [] for reading'],
            'append to a function bound later' => ['<?php test($arr[]); function test($a) {}', null, null],
            'append by reference' => ['<?php function test(&$a) {} test($arr[]);', null, null],
            'append to a variadic reference' => ['<?php function test($a, &...$b) {} test(1, $arr[], $c[]);', null, null],
            'append by an unknown name' => ['<?php function test($a, ...$r) {} test(b: $arr[]);', null, null],
            'append unqualified in a namespace' => ['<?php namespace N; function test($a) {} test($arr[]);', null, null],
            'append to a conditional function' => ['<?php if (1) { function test($a) {} } test($arr[]);', null, null],
            'append in the function itself' => ['<?php function test($a) { test($arr[]); }', null, null],
            'append after unpacking' => ['<?php function test($a) {} test(...$x, $arr[]);', $order, 'Cannot use positional argument after argument unpacking'],
            'append to a function without parameters' => ['<?php function test() {} test($arr[]);', $write, 'Cannot use [] for reading'],
            'append to a variadic by value' => ['<?php function test($a, ...$r) {} test(1, 2, $arr[]);', $write, 'Cannot use [] for reading'],
            'append named as a variadic' => ['<?php function test($a, ...$r) {} test(r: $arr[]);', null, null],
            'append by name after unpacking' => ['<?php function test($a) {} test(...$x, a: $arr[]);', null, null],
            'nullsafe append as an argument' => ['<?php f($a?->b[]);', $write, 'Cannot use [] for reading'],
            'nullsafe append by reference' => ['<?php function test(&$a) {} test($a?->b[]);', $write, 'Cannot use [] for reading'],
            'nullsafe call append as an argument' => ['<?php $o->m($a?->b()[]);', $write, 'Cannot use [] for reading'],
            'nullsafe append as a named argument' => ['<?php new A(x: $a?->b[0][]);', $write, 'Cannot use [] for reading'],
            'append in a nullsafe argument index' => ['<?php f($a?->b[$c[]]);', $write, 'Cannot use [] for reading'],
        ]);

        // Zend stops at its first error: one append, one error, whichever check reports it.
        foreach ([
            '<?php function test($a) {} test(a: 1, $arr[]);',
            '<?php function test($a) {} test($a?->b[]);',
            '<?php function test($a) {} test($GLOBALS[]);',
            '<?php function test($a) {} test($GLOBALS[][]);',
        ] as $source) {
            $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source, new ParseConfig(targetVersion: PhpVersion::Php85));
            self::assertCount(1, $result->diagnostics->errors(), $source);
        }

        // One error each: the first unpacking of a value, the parser's class of a literal.
        $errors = static fn(string $source): array => array_map(
            static fn($d): string => $d->message,
            (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source)->diagnostics->errors(),
        );
        self::assertSame(['Only arrays and Traversables can be unpacked, int given'], $errors('<?php var_dump([...1, ...null]);'));
        self::assertSame(['Illegal class name'], $errors('<?php const X = (1)::C;'));

        // A pipe compiles as the call it is (PHP 8.5).
        $this->assertTarget('<?php [&$a] = $b |> f(...);', PhpVersion::Php85, null, null, 'list reference to a pipe');
        $this->assertTarget('<?php [&$a] = $b |> f(...);', PhpVersion::Php86, null, null, 'list reference to a pipe');

        // PHP 8.5 takes an empty statement before strict_types, such as a closing tag (GH-19719).
        $source = "<?php // a comment\n?>\n<?php\ndeclare(strict_types=1);";
        $this->assertTarget($source, PhpVersion::Php84, DiagnosticCode::INVALID_SCRIPT_STRUCTURE, 'strict_types declaration must be the very first statement in the script', 'GH-19719');
        $this->assertTarget($source, PhpVersion::Php85, null, null, 'GH-19719');
        $this->assertTarget($source, PhpVersion::Php86, null, null, 'GH-19719');
        $this->assertTarget("<?php echo 1 ?>\n<?php declare(strict_types=1);", PhpVersion::Php85, DiagnosticCode::INVALID_SCRIPT_STRUCTURE, 'strict_types declaration must be the very first statement in the script', 'statement then closing tag');
        $this->assertTarget('<?php ?><?php declare(strict_types=1) { echo 1; }', PhpVersion::Php84, DiagnosticCode::INVALID_SCRIPT_STRUCTURE, 'strict_types declaration must be the very first statement in the script', 'closing tag then a declare block');

        // The parser marks the statement after such an empty statement only.
        $ast = (new PhpParser())->parse('<?php ?><?php echo 1; echo 2; function f() { ?><?php echo 3; }')->ast;
        self::assertNotNull($ast);
        $statements = $ast->children();
        self::assertTrue($statements[0]->attribute('afterEmptyStatement'));
        self::assertNull($statements[1]->attribute('afterEmptyStatement'));
        $body = $statements[2] instanceof \KaririCode\Parser\Core\AST\Decl\FunctionNode ? $statements[2]->body() : null;
        self::assertNull($body?->children()[0]?->attribute('afterEmptyStatement'));
    }

    #[Test]
    public function controlFlowBreakContinueDefaultsAndGoto(): void
    {
        $code = DiagnosticCode::INVALID_CONTROL_FLOW;
        $this->assertAllTargets([
            'valid break in loop and finally' => ['<?php while (true) { break 1; } try {} finally { while (true) { break; } }', null, null],
            'valid break hex and parens' => ['<?php while (true) { break (0x1); }', null, null],
            'valid continue in nested loop' => ['<?php while (true) { for (;;) { continue 2; } }', null, null],
            'break outside loop' => ['<?php break;', $code, "'break' not in the 'loop' or 'switch' context"],
            'continue outside loop' => ['<?php continue;', $code, "'continue' not in the 'loop' or 'switch' context"],
            'break 0' => ['<?php while (true) { break 0; }', $code, "'break' operator accepts only positive integers"],
            'break float' => ['<?php while (true) { break 1.0; }', $code, "'break' operator accepts only positive integers"],
            'break string' => ['<?php while (true) { break "1"; }', $code, "'break' operator with non-integer operand is no longer supported"],
            'break variable' => ['<?php while (true) { break $x; }', $code, "'break' operator with non-integer operand is no longer supported"],
            'break exceeds loop depth' => ['<?php while (true) { break 2; }', $code, "Cannot 'break' 2 levels"],
            'break out of finally' => ['<?php while (true) { try {} finally { break; } }', $code, 'jump out of a finally block is disallowed'],
            'break 2 out of loop in finally' => ['<?php while (true) { try {} finally { while (true) { break 2; } } }', $code, 'jump out of a finally block is disallowed'],
            'continue out of finally' => ['<?php while (true) { try {} finally { continue; } }', $code, 'jump out of a finally block is disallowed'],
            'closure resets loop depth' => ['<?php while (true) { $f = function () { break; }; }', $code, "'break' not in the 'loop' or 'switch' context"],
            'duplicate switch default after case emits once' => ['<?php switch ($x) { case 1: break; default: break; default: break; default: break; }', $code, 'Switch statements may only contain one default clause'],
            'single switch default valid' => ['<?php switch ($x) { case 1: break; default: break; }', null, null],
            'duplicate match default after arm emits once' => ['<?php match ($x) { 1 => 0, default => 1, default => 2, default => 3 };', $code, 'Match expressions may only contain one default arm'],
            'single match default valid' => ['<?php match ($x) { 1 => 2, default => 3 };', null, null],
            'valid goto out of loop and inside finally' => ['<?php while (true) { goto out; } out: try {} finally { goto fin; fin: }', null, null],
            'valid goto within nested loops to outer loop' => ['<?php while (true) { outer: while (true) { goto outer; } }', null, null],
            'valid goto scoped per function' => ['<?php function f() { goto a; a: } goto a; a:', null, null],
            'goto undefined label' => ['<?php goto missing;', $code, "'goto' to undefined label 'missing'"],
            'goto undefined inside function' => ['<?php function f() { goto missing; }', $code, "'goto' to undefined label 'missing'"],
            'duplicate label' => ['<?php a: a:', $code, "Label 'a' already defined"],
            'goto into loop' => ['<?php goto a; while (true) { a: break; }', $code, "'goto' into loop or switch statement is disallowed"],
            'goto between sibling loops' => ['<?php while (true) { goto a; } while (true) { a: break; }', $code, "'goto' into loop or switch statement is disallowed"],
            'goto from outer loop into inner loop' => ['<?php while (true) { goto a; while (true) { a: break; } }', $code, "'goto' into loop or switch statement is disallowed"],
            'goto into switch' => ['<?php goto a; switch (1) { case 1: a: break; }', $code, "'goto' into loop or switch statement is disallowed"],
            'goto into finally' => ['<?php goto a; try {} finally { a: }', $code, 'jump into a finally block is disallowed'],
            'goto out of finally' => ['<?php try {} finally { goto a; } a:', $code, 'jump out of a finally block is disallowed'],
            'goto between sibling finally blocks' => ['<?php try {} finally { goto a; } try {} finally { a: }', $code, 'jump out of a finally block is disallowed'],
            'valid goto into an if block' => ['<?php goto a; if (true) { a: }', null, null],
            'goto between loops around a finally' => ['<?php while (true) { goto a; } try {} finally {} while (true) { a: break; }', $code, "'goto' into loop or switch statement is disallowed"],
            'goto into a nested finally' => ['<?php try {} finally { goto a; try {} finally { a: } }', $code, 'jump into a finally block is disallowed'],
            'goto between finally blocks around a loop' => ['<?php try {} finally { goto a; } while (true) { break; } try {} finally { a: }', $code, 'jump out of a finally block is disallowed'],
            'duplicate label in a loop' => ['<?php a: while (true) { a: break; } goto a;', $code, "Label 'a' already defined"],
            'goto out of a method' => ['<?php class C { function m() { goto a; } } a:', $code, "'goto' to undefined label 'a'"],
            'goto out of a closure' => ['<?php $f = function () { goto a; }; a:', $code, "'goto' to undefined label 'a'"],
            'goto out of a property hook' => ['<?php class C { public $p { get { goto a; } } } a:', $code, "'goto' to undefined label 'a'"],
        ]);

        // Multiple gotos in one scope continue validating after an undefined label.
        $multi = (new PhpParser(new NameBinder(), new PhpTypeChecker()))
            ->parse('<?php goto missing; goto a; while (true) { a: break; }', new ParseConfig(targetVersion: PhpVersion::Php84))
            ->diagnostics->errors();
        self::assertCount(2, $multi);
        self::assertSame("'goto' to undefined label 'missing'", $multi[0]->message);
        self::assertSame("'goto' into loop or switch statement is disallowed", $multi[1]->message);
    }

    #[Test]
    public function attributeDeclarationTargets(): void
    {
        $code = DiagnosticCode::INVALID_ATTRIBUTE_TARGET;
        $this->assertAllTargets([
            'attribute unpack' => ['<?php #[A(...[1, 2])] class C {}', DiagnosticCode::INVALID_ARGUMENT_ORDER, 'Cannot use unpacking in attribute argument list'],
            'attribute dynamic class' => ['<?php #[A(a->b::c)] function f() {}', DiagnosticCode::INVALID_CONSTANT_EXPRESSION, 'Dynamic class names are not allowed in compile-time class constant references'],
            'attribute literal class' => ['<?php #[A(("A")::X)] class C {}', null, null],
            'attribute mixed case repeat' => ['<?php #[aTTribute] #[Attribute] class C {}', $code, 'Attribute "aTTribute" must not be repeated'],
            'namespaced readonly class' => ['<?php namespace App; #[\AllowDynamicProperties] readonly class C {}', $code, 'Cannot apply #[\AllowDynamicProperties] to readonly class App\C'],
            'anonymous readonly class' => ['<?php $o = new #[\AllowDynamicProperties] readonly class {};', $code, 'Cannot apply #[\AllowDynamicProperties] to readonly class class@anonymous'],
            'anonymous readonly class with a parent' => ['<?php namespace App; $o = new #[\AllowDynamicProperties] readonly class extends \P\Q {};', $code, 'Cannot apply #[\AllowDynamicProperties] to readonly class P\Q@anonymous'],
            'concrete attribute' => ['<?php #[Attribute] final class Demo {}', null, null],
            'local attribute' => ['<?php namespace App; #[Attribute] trait Demo {}', null, null],
            'repeated attribute' => ['<?php #[Attribute, Attribute] class Demo {}', $code, 'Attribute "Attribute" must not be repeated'],
            'function target' => ['<?php #[aTTribute] function f() {}', $code, 'Attribute "aTTribute" cannot target function (allowed targets: class)'],
        ]);

        foreach (['abstract class', 'enum', 'interface', 'trait'] as $kind) {
            $source = "<?php #[Attribute] {$kind} Demo {}";
            $this->assertTarget($source, PhpVersion::Php84, null);
            foreach ([PhpVersion::Php85, PhpVersion::Php86] as $target) {
                $this->assertTarget($source, $target, $code, "Cannot apply #[\\Attribute] to {$kind} Demo");
            }
        }

        foreach ([PhpVersion::Php85, PhpVersion::Php86] as $target) {
            $this->assertTarget('<?php #[Attribute, Attribute] abstract class C {}', $target, $code, 'Attribute "Attribute" must not be repeated');
            $this->assertTarget('<?php namespace App; #[\Deprecated] class C {}', $target, $code, 'Cannot apply #[\Deprecated] to class App\C');
            $this->assertTarget('<?php namespace App; $o = new #[\Deprecated] class implements I {};', $target, $code, 'Cannot apply #[\Deprecated] to class App\I@anonymous');
            $this->assertTarget('<?php #[Attribute] const EXAMPLE = 1;', $target, $code, 'Attribute "Attribute" cannot target constant (allowed targets: class)');
            $this->assertTarget('<?php namespace App; use Attribute as A; #[A] trait Demo {}', $target, $code, 'Cannot apply #[\Attribute] to trait App\Demo');
            $this->assertTarget('<?php #[Attribute, DelayedTargetValidation] interface Demo {}', $target, null);
            $this->assertTarget('<?php #[DelayedTargetValidation, Attribute] const X = 1;', $target, null);
        }
    }

    #[Test]
    public function nativeAttributeMessages(): void
    {
        $targetCode = DiagnosticCode::INVALID_ATTRIBUTE_TARGET;
        $this->assertAllTargets([
            'return type on function' => ['<?php #[ReturnTypeWillChange] function f() {}', $targetCode, 'Attribute "ReturnTypeWillChange" cannot target function (allowed targets: method)'],
            'return type on property' => ['<?php class C { #[ReturnTypeWillChange] public int $p; }', $targetCode, 'Attribute "ReturnTypeWillChange" cannot target property (allowed targets: method)'],
            'target before repetition' => ['<?php #[Attribute, Attribute] function f() {}', $targetCode, 'Attribute "Attribute" cannot target function (allowed targets: class)'],
        ]);

        foreach ([PhpVersion::Php85, PhpVersion::Php86] as $target) {
            $this->assertTarget('<?php function f(#[Deprecated] $v) {}', $target, $targetCode, 'Attribute "Deprecated" cannot target parameter (allowed targets: class, function, method, class constant, constant)');
            $this->assertTarget('<?php #[DelayedTargetValidation, aTTribute, Attribute] trait T {}', $target, $targetCode, 'Attribute "aTTribute" must not be repeated');
            $code = DiagnosticCode::INVALID_NO_DISCARD;
            foreach (['get => 1;', 'set { $this->p = $value; }'] as $hook) {
                $this->assertTarget('<?php class C { public int $p { #[NoDiscard] ' . $hook . ' } }', $target, $code, '#[\NoDiscard] is not supported for property hooks');
            }
            $this->assertTarget('<?php namespace App; class C { #[\NoDiscard] function __ClOnE() {} }', $target, $code, 'Method App\C::__ClOnE cannot be #[\NoDiscard]');
            $this->assertTarget('<?php namespace App; class C { #[\NoDiscard] function __clone() {} }', $target, $code, 'Method App\C::__clone cannot be #[\NoDiscard]');
        }
    }

    #[Test]
    public function dynamicClassNamesInConstantExpressions(): void
    {
        $code = DiagnosticCode::INVALID_CONSTANT_EXPRESSION;
        $dynamic = 'Dynamic class names are not allowed in compile-time class constant references';
        // Zend checks the class of `X::C` before the operands below it,
        // once its evaluation has folded what it can.
        $this->assertAllTargets([
            'offset of a variable' => ['<?php const X = $a[0]::C;', $code, $dynamic],
            'call' => ['<?php class K { const X = f()::C; }', $code, $dynamic],
            'static property' => ['<?php const X = A::$b::C;', $code, $dynamic],
            'new' => ['<?php class K { const X = (new A)::C; }', $code, $dynamic],
            'new without parentheses' => ['<?php const X = new A()::C;', $code, $dynamic],
            'interpolation' => ['<?php const X = ("A$b")::C;', $code, $dynamic],
            'instanceof' => ["<?php const X = ('A' instanceof B)::C;", $code, $dynamic],
            'left operand' => ["<?php const X = (\$x . 'A')::C;", $code, $dynamic],
            'right operand' => ["<?php const X = ('A' . \$x)::C;", $code, $dynamic],
            'operand after a true left side' => ['<?php const X = (true && $x)::C;', $code, $dynamic],
            'operand of xor' => ['<?php const X = (A xor $x)::C;', $code, $dynamic],
            'silenced constant' => ['<?php const X = (@A)::C;', $code, $dynamic],
            'negated variable' => ['<?php const X = (-$x)::C;', $code, $dynamic],
            'kept branch' => ["<?php const X = (true ? \$x : 'B')::C;", $code, $dynamic],
            'condition' => ["<?php const X = (\$x ? 'A' : 'B')::C;", $code, $dynamic],
            'right of null coalescing' => ['<?php const X = (null ?? $x)::C;', $code, $dynamic],
            'offset of new' => ['<?php const X = [new A][0]::C;', $code, $dynamic],
            'key' => ["<?php const X = [\$k => 'A'][0]::C;", $code, $dynamic],
            'class name of an expression' => ['<?php const X = ((A)::class)::C;', $code, $dynamic],
            'uppercase class name of an expression' => ['<?php const X = ((A)::CLASS)::C;', $code, $dynamic],
            'branches no constant folds' => ['<?php const X = (PHP_INT_SIZE ? new A : new B)::C;', $code, $dynamic],
            'class name of a variable' => ['<?php const X = $x::class::C;', $code, $dynamic],
            'dynamic member of a variable' => ["<?php const X = \$x::{'C'};", $code, $dynamic],
            'dynamic member name' => ['<?php const X = A::{$x}::C;', $code, $dynamic],
            'enum property' => ["<?php enum E: string { case A = 'a'; const X = E::A->value::C; }", $code, $dynamic],
            'attribute argument' => ['<?php #[A(f()::C)] class K {}', $code, $dynamic],
            'dynamic member of static' => ["<?php class K { const X = static::{'C'}; }", $code, '"static::" is not allowed in compile-time constants'],
            'folded string' => ["<?php const X = ('A' . 'B')::C;", null, null],
            'folded offset' => ["<?php const X = ['A'][0]::C;", null, null],
            'string offset' => ["<?php const X = 'AB'[0]::C;", null, null],
            'dropped branch' => ["<?php const X = (true ? 'A' : \$x)::C;", null, null],
            'branch a constant may keep' => ["<?php const X = (PHP_INT_SIZE ? 'A' : new B)::C;", null, null],
            'short condition a constant may keep' => ['<?php const X = (PHP_EOL ?: new B)::C;', null, null],
            'left side a constant may keep' => ['<?php const X = (PHP_EOL ?? new B)::C;', null, null],
            'left side that decides' => ["<?php const X = (false && \$x ? 'A' : 'B')::C;", null, null],
            'left side a constant may decide' => ["<?php const X = (PHP_INT_SIZE || new A ? 'A' : 'B')::C;", null, null],
            'dropped right side' => ["<?php const X = ('A' ?? \$x)::C;", null, null],
            'class name' => ['<?php const X = A::class::C;', null, null],
            'class name of a string' => ["<?php const X = ('A')::class::C;", null, null],
            'class constant' => ["<?php class K { const B = 'A'; const X = self::B::C; }", null, null],
            'complement' => ["<?php const X = (~'A')::C;", null, null],
            'persistent constant' => ['<?php namespace N; const X = (\PHP_EOL)::C;', null, null],
        ]);

        // Zend stops at the first operand it refuses, here before the class constant.
        $errors = (new PhpParser(new NameBinder(), new PhpTypeChecker()))
            ->parse('<?php const X = [$x, f()::C];', new ParseConfig(targetVersion: PhpVersion::Php86))
            ->diagnostics->errors();
        self::assertSame('Constant expression contains invalid operations', $errors[0]->message);

        foreach ([PhpVersion::Php85, PhpVersion::Php86] as $target) {
            $this->assertTarget('<?php const X = (static function () {})::C;', $target, $code, $dynamic);
            $this->assertTarget('<?php const X = strlen(...)::C;', $target, $code, $dynamic);
            $this->assertTarget('<?php const X = ((string) $x)::C;', $target, $code, $dynamic);
            $this->assertTarget("<?php const X = ((string) 'A')::C;", $target, null);
        }
    }

    #[Test]
    public function noDiscardMessagesNameTheClassZendCompilesIn(): void
    {
        $code = DiagnosticCode::INVALID_NO_DISCARD;
        $void = static fn(string $kind): string => "A void {$kind} does not return a value, but #[\\NoDiscard] requires a return value";
        foreach ([PhpVersion::Php85, PhpVersion::Php86] as $target) {
            // CG(active_class_entry): a closure keeps the class it is in; a function declared by name leaves it.
            $this->assertTarget('<?php class A { function m() { $f = #[\NoDiscard] function (): void {}; } }', $target, $code, $void('method'));
            $this->assertTarget('<?php trait T { public $p = #[\NoDiscard] static function (): void {}; }', $target, $code, $void('method'));
            $this->assertTarget('<?php class A { function m() { $f = #[\NoDiscard] fn(): never => throw new E(); } }', $target, $code, 'A never returning method does not return a value, but #[\NoDiscard] requires a return value');
            $this->assertTarget('<?php $f = #[\NoDiscard] function (): void {};', $target, $code, $void('function'));
            $this->assertTarget('<?php class A { function m() { #[\NoDiscard] function f(): void {} } }', $target, $code, $void('function'));
            $this->assertTarget('<?php class A { function m() { function f() { $g = #[\NoDiscard] function (): void {}; } } }', $target, $code, $void('function'));
            $this->assertTarget('<?php $o = new class { #[\NoDiscard] public function __construct() {} };', $target, $code, 'Method class@anonymous::__construct cannot be #[\NoDiscard]');
            $this->assertTarget('<?php namespace N; $o = new class implements I, J { #[\NoDiscard] public function __destruct() {} };', $target, $code, 'Method N\I@anonymous::__destruct cannot be #[\NoDiscard]');
            $this->assertTarget('<?php trait T { #[\NoDiscard] public function __clone() {} }', $target, $code, 'Method T::__clone cannot be #[\NoDiscard]');
            $this->assertTarget('<?php enum E { #[\NoDiscard] public function __clone() {} }', $target, $code, 'Method E::__clone cannot be #[\NoDiscard]');
            $this->assertTarget('<?php interface I { #[\NoDiscard] public function __clone(); }', $target, $code, 'Method I::__clone cannot be #[\NoDiscard]');
        }
    }

    #[Test]
    public function builtinAttributeTargets(): void
    {
        $code = DiagnosticCode::INVALID_ATTRIBUTE_TARGET;
        $this->assertAllTargets([
            'AllowDynamicProperties on class valid' => ['<?php #[\AllowDynamicProperties] class C {}', null, null],
            'AllowDynamicProperties on interface' => ['<?php #[\AllowDynamicProperties] interface I {}', $code, 'Cannot apply #[\AllowDynamicProperties] to interface I'],
            'AllowDynamicProperties on trait' => ['<?php #[\AllowDynamicProperties] trait T {}', $code, 'Cannot apply #[\AllowDynamicProperties] to trait T'],
            'AllowDynamicProperties on enum' => ['<?php #[\AllowDynamicProperties] enum E {}', $code, 'Cannot apply #[\AllowDynamicProperties] to enum E'],
            'AllowDynamicProperties on readonly class' => ['<?php #[\AllowDynamicProperties] readonly class C {}', $code, 'Cannot apply #[\AllowDynamicProperties] to readonly class C'],
            'AllowDynamicProperties on method' => ['<?php class C { #[\AllowDynamicProperties] function f() {} }', $code, 'Attribute "AllowDynamicProperties" cannot target method (allowed targets: class)'],
            'SensitiveParameter on param valid' => ['<?php function f(#[\SensitiveParameter] string $p) {}', null, null],
            'SensitiveParameter on promoted valid' => ['<?php class C { public function __construct(#[\SensitiveParameter] public string $p) {} }', null, null],
            'SensitiveParameter on method' => ['<?php class C { #[\SensitiveParameter] function f() {} }', $code, 'Attribute "SensitiveParameter" cannot target method (allowed targets: parameter)'],
            'ReturnTypeWillChange on method valid' => ['<?php class C { #[\ReturnTypeWillChange] function f() {} }', null, null],
            'ReturnTypeWillChange on hook valid' => ['<?php class C { public int $x { #[\ReturnTypeWillChange] get => 1; } }', null, null],
            'ReturnTypeWillChange on class' => ['<?php #[\ReturnTypeWillChange] class C {}', $code, 'Attribute "ReturnTypeWillChange" cannot target class (allowed targets: method)'],
            'ReturnTypeWillChange on closure' => ['<?php $f = #[\ReturnTypeWillChange] function () {};', $code, 'Attribute "ReturnTypeWillChange" cannot target function (allowed targets: method)'],
            'Deprecated on function valid' => ['<?php #[\Deprecated] function f() {}', null, null],
            'Deprecated on method valid' => ['<?php class C { #[\Deprecated] function f() {} }', null, null],
            'Deprecated on class const valid' => ['<?php class C { #[\Deprecated] const X = 1; }', null, null],
            'Deprecated on enum case valid' => ['<?php enum E { #[\Deprecated] case A; }', null, null],
            'Deprecated on class' => ['<?php #[\Deprecated] class C {}', $code, null],
            'Deprecated on interface' => ['<?php #[\Deprecated] interface I {}', $code, null],
            'Deprecated on enum' => ['<?php #[\Deprecated] enum E {}', $code, null],
            'namespaced custom Override ignored' => ['<?php namespace App; #[Override] class C {}', null, null],
        ]);

        $this->assertTarget('<?php #[\Override] class C {}', PhpVersion::Php84, $code, 'Attribute "Override" cannot target class (allowed targets: method)');
        $this->assertTarget('<?php #[\Override] class C {}', PhpVersion::Php85, $code, 'Attribute "Override" cannot target class (allowed targets: method, property)');
        $this->assertTarget('<?php #[\Override] class C {}', PhpVersion::Php86, $code, 'Attribute "Override" cannot target class (allowed targets: method, property, class constant)');
        $this->assertTarget('<?php #[\Override] function f() {}', PhpVersion::Php84, $code, 'Attribute "Override" cannot target function (allowed targets: method)');
        $this->assertTarget('<?php #[\Override] function f() {}', PhpVersion::Php85, $code, 'Attribute "Override" cannot target function (allowed targets: method, property)');
        $this->assertTarget('<?php #[\Override] function f() {}', PhpVersion::Php86, $code, 'Attribute "Override" cannot target function (allowed targets: method, property, class constant)');
        $this->assertTarget('<?php $f = #[\Override] function () {};', PhpVersion::Php84, $code, 'Attribute "Override" cannot target function (allowed targets: method)');
        $this->assertTarget('<?php $f = #[\Override] function () {};', PhpVersion::Php85, $code, 'Attribute "Override" cannot target function (allowed targets: method, property)');
        $this->assertTarget('<?php $f = #[\Override] function () {};', PhpVersion::Php86, $code, 'Attribute "Override" cannot target function (allowed targets: method, property, class constant)');
        $this->assertTarget('<?php $f = #[\Override] fn () => 1;', PhpVersion::Php84, $code, 'Attribute "Override" cannot target function (allowed targets: method)');
        $this->assertTarget('<?php $f = #[\Override] fn () => 1;', PhpVersion::Php85, $code, 'Attribute "Override" cannot target function (allowed targets: method, property)');
        $this->assertTarget('<?php $f = #[\Override] fn () => 1;', PhpVersion::Php86, $code, 'Attribute "Override" cannot target function (allowed targets: method, property, class constant)');
        $this->assertTarget('<?php function f(#[\Override] int $x) {}', PhpVersion::Php84, $code, 'Attribute "Override" cannot target parameter (allowed targets: method)');
        $this->assertTarget('<?php function f(#[\Override] int $x) {}', PhpVersion::Php85, $code, 'Attribute "Override" cannot target parameter (allowed targets: method, property)');
        $this->assertTarget('<?php function f(#[\Override] int $x) {}', PhpVersion::Php86, $code, 'Attribute "Override" cannot target parameter (allowed targets: method, property, class constant)');
        $this->assertTarget('<?php class C { #[\Deprecated] public int $x; }', PhpVersion::Php84, $code, 'Attribute "Deprecated" cannot target property (allowed targets: function, method, class constant)');
        $this->assertTarget('<?php class C { #[\Deprecated] public int $x; }', PhpVersion::Php85, $code, 'Attribute "Deprecated" cannot target property (allowed targets: class, function, method, class constant, constant)');
        $this->assertTarget('<?php class C { #[\Deprecated] public int $x; }', PhpVersion::Php86, $code, 'Attribute "Deprecated" cannot target property (allowed targets: class, function, method, class constant, constant)');
        $this->assertTarget('<?php namespace App { use Override; #[Override] class C {} }', PhpVersion::Php84, $code, 'Attribute "Override" cannot target class (allowed targets: method)');
        $this->assertTarget('<?php namespace App { use Override; #[Override] class C {} }', PhpVersion::Php85, $code, 'Attribute "Override" cannot target class (allowed targets: method, property)');
        $this->assertTarget('<?php namespace App { use Override; #[Override] class C {} }', PhpVersion::Php86, $code, 'Attribute "Override" cannot target class (allowed targets: method, property, class constant)');
        $this->assertTarget('<?php namespace App; use Override; #[Override] class C {}', PhpVersion::Php84, $code, 'Attribute "Override" cannot target class (allowed targets: method)');
        $this->assertTarget('<?php namespace App; use Override; #[Override] class C {}', PhpVersion::Php85, $code, 'Attribute "Override" cannot target class (allowed targets: method, property)');
        $this->assertTarget('<?php namespace App; use Override; #[Override] class C {}', PhpVersion::Php86, $code, 'Attribute "Override" cannot target class (allowed targets: method, property, class constant)');
        // Version-specific attribute targets.
        $this->assertTarget('<?php class C { #[\Override] const X = 1; }', PhpVersion::Php84, $code, 'Attribute "Override" cannot target class constant (allowed targets: method)');
        $this->assertTarget('<?php class C { #[\Override] const X = 1; }', PhpVersion::Php85, $code, 'Attribute "Override" cannot target class constant (allowed targets: method, property)');
        $this->assertTarget('<?php #[\Override] const FOO = 1;', PhpVersion::Php85, $code, 'Attribute "Override" cannot target constant (allowed targets: method, property)');
        $this->assertTarget('<?php #[\Deprecated] trait T {}', PhpVersion::Php84, $code, 'Attribute "Deprecated" cannot target class (allowed targets: function, method, class constant)');
        $this->assertTarget('<?php #[\Deprecated] trait T {}', PhpVersion::Php85, null);
        $this->assertTarget('<?php #[\Deprecated] trait T {}', PhpVersion::Php86, null);
        $this->assertTarget('<?php #[\Deprecated] interface I {}', PhpVersion::Php85, $code, 'Cannot apply #[\Deprecated] to interface I');
        $this->assertTarget('<?php #[\Deprecated] enum E {}', PhpVersion::Php85, $code, 'Cannot apply #[\Deprecated] to enum E');
        $this->assertTarget('<?php #[\NoDiscard] class C {}', PhpVersion::Php84, null);
        $this->assertTarget('<?php #[\NoDiscard] class C {}', PhpVersion::Php85, $code, 'Attribute "NoDiscard" cannot target class (allowed targets: function, method)');
        $this->assertTarget('<?php #[\NoDiscard] class C {}', PhpVersion::Php86, $code, 'Attribute "NoDiscard" cannot target class (allowed targets: function, method)');
        $this->assertTarget('<?php #[\DelayedTargetValidation, \Deprecated] class C {}', PhpVersion::Php84, $code, 'Attribute "Deprecated" cannot target class (allowed targets: function, method, class constant)');
        $this->assertTarget('<?php #[\DelayedTargetValidation, \Deprecated] class C {}', PhpVersion::Php85, null);
        $this->assertTarget('<?php #[\DelayedTargetValidation, \AllowDynamicProperties] interface I {}', PhpVersion::Php85, null);
        $this->assertTarget('<?php #[\Deprecated] const FOO = 1;', PhpVersion::Php85, null);

        // Repeated built-in attributes (5 in PHP 8.4; 7 in PHP 8.5-8.6, even under DelayedTargetValidation).
        $this->assertAllTargets([
            'repeated Override' => ['<?php class A { function m() {} } class B extends A { #[\Override, \Override] function m() {} }', $code, 'Attribute "Override" must not be repeated'],
            'repeated Deprecated' => ['<?php #[\Deprecated, \Deprecated] function f() {}', $code, 'Attribute "Deprecated" must not be repeated'],
            'repeated AllowDynamicProperties' => ['<?php #[\AllowDynamicProperties, \AllowDynamicProperties] class C {}', $code, 'Attribute "AllowDynamicProperties" must not be repeated'],
            'repeated SensitiveParameter' => ['<?php function f(#[\SensitiveParameter, \SensitiveParameter] $x) {}', $code, 'Attribute "SensitiveParameter" must not be repeated'],
            'repeated ReturnTypeWillChange' => ['<?php class C { #[\ReturnTypeWillChange, \ReturnTypeWillChange] function m() {} }', $code, 'Attribute "ReturnTypeWillChange" must not be repeated'],
        ]);
        $this->assertTarget('<?php #[\NoDiscard, \NoDiscard] function f() {}', PhpVersion::Php84, null);
        $this->assertTarget('<?php #[\NoDiscard, \NoDiscard] function f() {}', PhpVersion::Php85, $code, 'Attribute "NoDiscard" must not be repeated');
        $this->assertTarget('<?php #[\NoDiscard, \NoDiscard] function f() {}', PhpVersion::Php86, $code, 'Attribute "NoDiscard" must not be repeated');
        $this->assertTarget('<?php #[\DelayedTargetValidation, \DelayedTargetValidation] class C {}', PhpVersion::Php84, null);
        $this->assertTarget('<?php #[\DelayedTargetValidation, \DelayedTargetValidation] class C {}', PhpVersion::Php85, $code, 'Attribute "DelayedTargetValidation" must not be repeated');
        $this->assertTarget('<?php #[\DelayedTargetValidation, \DelayedTargetValidation] class C {}', PhpVersion::Php86, $code, 'Attribute "DelayedTargetValidation" must not be repeated');
        $this->assertTarget('<?php #[\DelayedTargetValidation, \Deprecated, \Deprecated] class C {}', PhpVersion::Php85, $code, 'Attribute "Deprecated" must not be repeated');
        // Promoted parameters accept both TARGET_PARAMETER (SensitiveParameter) and TARGET_PROPERTY (Override on 8.5+).
        $this->assertAllTargets([
            'SensitiveParameter on promoted param valid' => ['<?php class C { public function __construct(#[\SensitiveParameter] public int $x) {} }', null, null],
        ]);
        $this->assertTarget('<?php class A { public int $x; } class B extends A { public function __construct(#[\Override] public int $x) {} }', PhpVersion::Php85, null);
    }

    #[Test]
    public function php84OverrideOnPropertyRejectedStandaloneAndIntegrated(): void
    {
        $source = '<?php class A { public int $x; } class B extends A { #[\Override] public int $x; }';
        $ast = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);

        // Standalone BuiltinAttributeRules::check() rejects PHP 8.4 property Override directly
        $standalone84 = new DiagnosticBag();
        BuiltinAttributeRules::check(ast: $ast, bag: $standalone84, context: new SemanticContext(targetVersion: PhpVersion::Php84));
        self::assertCount(1, $standalone84->errors());
        self::assertSame(DiagnosticCode::INVALID_ATTRIBUTE_TARGET, $standalone84->errors()[0]->code);
        self::assertSame('Attribute "Override" cannot target property (allowed targets: method)', $standalone84->errors()[0]->message);

        // Standalone accepts PHP 8.5 and 8.6
        foreach ([PhpVersion::Php85, PhpVersion::Php86] as $v) {
            $bag = new DiagnosticBag();
            BuiltinAttributeRules::check(ast: $ast, bag: $bag, context: new SemanticContext(targetVersion: $v));
            self::assertSame([], $bag->errors(), $v->name);
        }

        // Integrated PhpParser emits exactly one 9819 diagnostic in PHP 8.4 (no duplication) and 0 in 8.5/8.6
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $r84 = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php84));
        self::assertCount(1, $r84->diagnostics->errors());
        self::assertSame(DiagnosticCode::INCOMPATIBLE_INHERITANCE, $r84->diagnostics->errors()[0]->code);
        self::assertSame('Attribute "Override" cannot target property (allowed targets: method)', $r84->diagnostics->errors()[0]->message);
        self::assertSame([], $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php85))->diagnostics->errors());
        self::assertSame([], $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php86))->diagnostics->errors());
    }

    #[Test]
    public function objectAndIterableRedundancies(): void
    {
        $code = DiagnosticCode::INVALID_DECLARATION_TYPE;
        $this->assertAllTargets([
            'object|Foo' => ['<?php function f(object|Foo $x) {}', $code, 'Type foo|object contains both object and a class type, which is redundant'],
            'object|static' => ['<?php class C { function f(): object|static {} }', $code, 'Type static|object contains both object and a class type, which is redundant'],
            'object|(A&B)' => ['<?php function f(object|(A&B) $x) {}', $code, 'Type (a&b)|object contains both object and a class type, which is redundant'],
            'object|null valid' => ['<?php function f(object|null $x) {}', null, null],
            'object|array valid' => ['<?php function f(object|array $x) {}', null, null],
            'object|iterable valid' => ['<?php function f(object|iterable $x) {}', null, null],
            'object|callable valid' => ['<?php function f(object|callable $x) {}', null, null],
            'iterable|Traversable root' => ['<?php function f(iterable|Traversable $x) {}', $code, 'Duplicate type Traversable is redundant'],
            'iterable|\Traversable in ns' => ['<?php namespace N; function f(iterable|\Traversable $x) {}', $code, 'Duplicate type Traversable is redundant'],
            'iterable|Traversable in ns valid' => ['<?php namespace N; function f(iterable|Traversable $x) {}', null, null],
            'iterable|Traversable in braced ns valid' => ['<?php namespace N { function f(iterable|Traversable $x) {} }', null, null],
            'iterable|Traversable in global braced ns' => ['<?php namespace { function f(iterable|Traversable $x) {} }', $code, 'Duplicate type Traversable is redundant'],
            'iterable|Traversable after braced ns restored' => ['<?php namespace N {} namespace { function f(iterable|Traversable $x) {} }', $code, 'Duplicate type Traversable is redundant'],
            // Shared-member non-subset DNF forces isSubsetLookup() to verify every member and return false
            'DNF shared members non-subset valid' => ['<?php function f((A&B)|(B&C)|(A&C&D) $x) {}', null, null],
        ]);
    }

    #[Test]
    public function relativeObjectRedundancyMessagesByTarget(): void
    {
        $code = DiagnosticCode::INVALID_DECLARATION_TYPE;
        foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $target) {
            $self = $target === PhpVersion::Php84 ? 'self' : 'c';
            $parent = $target === PhpVersion::Php84 ? 'parent' : 'a';
            $this->assertTarget('<?php class C { function f(object|self $x) {} }', $target, $code, "Type {$self}|object contains both object and a class type, which is redundant");
            $this->assertTarget('<?php class B extends A { function f(object|parent $x) {} }', $target, $code, "Type {$parent}|object contains both object and a class type, which is redundant");
        }
    }

    /** @return array<string, array{string, bool}> */
    private static function lexicalTypeCases(PhpVersion $target): array
    {
        return [
            'shadowed Traversable alias' => ['<?php use Foo as Traversable; function f(iterable|Traversable $x) {}', true],
            'Traversable imported alias' => ['<?php namespace N; use Traversable as T; function f(iterable|T $x) {}', false],
            'absolute duplicate in global namespace' => ['<?php function f(A|\A $x) {}', false],
            'absolute distinct in namespace' => ['<?php namespace N; function f(A|\A $x) {}', true],
            'namespace relative duplicate' => ['<?php namespace N; function f(A|namespace\A $x) {}', false],
            'namespace relative distinct from imported alias' => ['<?php namespace N; use Foo as T; function f(T|namespace\T $x) {}', true],
            'alias and absolute duplicate' => ['<?php namespace N; use Foo\Bar as T; function f(T|\Foo\Bar $x) {}', false],
            'group import and absolute duplicate' => ['<?php namespace N; use Foo\{Bar as T, Baz}; function f(T|\Foo\Bar $x) {}', false],
            'qualified prefix alias duplicate' => ['<?php namespace N; use Foo as X; function f(X\Bar|\Foo\Bar $x) {}', false],
            'case insensitive import alias' => ['<?php namespace N; use Foo as T; function f(t|\FOO $x) {}', false],
            'intersection alias duplicate' => ['<?php use Foo as T; function f(T&\Foo $x) {}', false],
            'DNF alias duplicate' => ['<?php namespace N; use Foo as A; function f((A&B)|(\Foo&namespace\B) $x) {}', false],
            'DNF alias subset' => ['<?php namespace N; use Foo as A; function f((A&B)|(\Foo&namespace\B&C) $x) {}', false],
            'function import does not shadow type' => ['<?php use function Foo as Traversable; function f(iterable|Traversable $x) {}', false],
            'constant import does not shadow type' => ['<?php use const Foo as Traversable; function f(iterable|Traversable $x) {}', false],
            'separate namespace import sections' => ['<?php namespace A { use Traversable as T; } namespace B { function f(iterable|T $x) {} }', true],
            'reopened namespace resets imports' => ['<?php namespace N; use Traversable as T; namespace N; function f(iterable|T $x) {}', true],
            'source order before import' => ['<?php namespace N; function f(iterable|T $x) {} use Traversable as T;', true],
            'source order after import' => ['<?php namespace N; use Traversable as T; function f(iterable|T $x) {}', false],
            'relative self and explicit owner' => ['<?php class A { function f(self|A $x) {} }', $target === PhpVersion::Php84],
            'relative parent and explicit parent' => ['<?php class B extends A { function f(parent|A $x) {} }', $target === PhpVersion::Php84],
            'relative self intersection with explicit owner' => ['<?php class A { function f(self&A $x) {} }', false],
            'relative parent with aliased parent' => ['<?php namespace N; use X\Base as P; class B extends P { function f(parent|\X\Base $x) {} }', $target === PhpVersion::Php84],
            'relative self in trait union' => ['<?php trait T { function f(self|T $x) {} }', true],
            'relative self in trait intersection' => ['<?php trait T { function f(self&X $x) {} }', false],
            'relative self in closure union' => ['<?php class A { function f() { return function (self|A $x) {}; } }', true],
            'relative self in closure intersection' => ['<?php class A { function f() { return function (self&X $x) {}; } }', false],
            'relative self in anonymous intersection' => ['<?php $x = new class { function f(self&X $x) {} };', false],
            'relative closure without enclosing class' => ['<?php function f() { return function (self $x): parent {}; }', true],
        ];
    }

    #[Test]
    public function lexicalTypeIdentityAcrossTargets(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $target) {
            foreach (self::lexicalTypeCases($target) as $label => [$source, $expected]) {
                $result = $parser->parse($source, new ParseConfig(targetVersion: $target));
                self::assertSame($expected, !$result->hasErrors(), $label . ': ' . $target->name);
                if (!$expected) {
                    self::assertContains(DiagnosticCode::INVALID_DECLARATION_TYPE, array_map(static fn($d): int => $d->code, $result->diagnostics->errors()));
                }
            }
        }
        // Reusing the parser must not retain imported names from an earlier file.
        self::assertTrue($parser->parse('<?php use Traversable as T; function f(iterable|T $x) {}')->hasErrors());
        self::assertFalse($parser->parse('<?php function f(iterable|T $x) {}')->hasErrors());
    }

    #[Test]
    public function invalidJumpStopsAfterOneDiagnostic(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $target) {
            foreach (['<?php break 0;', '<?php continue 0;', '<?php break $level;'] as $source) {
                $errors = $parser->parse($source, new ParseConfig(targetVersion: $target))->diagnostics->errors();
                $flow = array_values(array_filter($errors, static fn($d): bool => $d->code === DiagnosticCode::INVALID_CONTROL_FLOW));
                self::assertCount(1, $flow, $source);
            }
        }
    }

    #[Test]
    public function dnfValidationScalesAndHonorsResourceBudget(): void
    {
        // Dense overlapping DNF: every member appears 12 times (12x12 = 144 distinct intersections)
        $parts = [];
        for ($i = 0; $i < 12; ++$i) {
            for ($j = 0; $j < 12; ++$j) {
                $parts[] = "(G{$i}&H{$j})";
            }
        }
        $source = '<?php function f(' . implode('|', $parts) . ' $v) {}';

        // Valid dense DNF completes cleanly without budget exhaustion
        $ok = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source);
        self::assertSame([], $ok->diagnostics->errors());

        // Tight budget cancels inside TypeDeclarationRules::dnfSubsetViolation()
        $ast = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);

        $ticks = 0;
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(
            limits: new ResourceLimits(
                cancellationProbe: static function () use (&$ticks): bool {
                    return ++$ticks > 500;
                },
            ),
            bag: $bag,
        );

        $this->expectException(ResourceExhausted::class);
        (new PhpTypeChecker())->check(ast: $ast, symbols: new SymbolTable(), bag: $bag, budget: $budget);
    }

    #[Test]
    public function builtinAttributePassHonorsResourceBudget(): void
    {
        $source = '<?php namespace App { use Override; #[Override] class C { #[Override] public function f() {} } }';
        $ticks = 0;
        $config = new ParseConfig(
            limits: new ResourceLimits(
                cancellationProbe: static function () use (&$ticks): bool {
                    return ++$ticks > 20;
                },
            ),
        );
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source, $config);
        $codes = array_map(static fn($d): int => $d->code, $result->diagnostics->errors());
        self::assertContains(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $codes);
    }

    #[Test]
    public function aNullableVoidOrNeverReturnTypeIsItsOneError(): void
    {
        foreach (['void' => 'Void', 'never' => 'never'] as $type => $name) {
            foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $target) {
                $errors = (new PhpParser(new NameBinder(), new PhpTypeChecker()))
                    ->parse("<?php function f(): ?{$type} { return 1; }", new ParseConfig(targetVersion: $target))
                    ->diagnostics->errors();

                self::assertSame(["{$name} can only be used as a standalone type"], \array_map(static fn($d): string => $d->message, $errors), $target->name);
            }
        }
    }

    #[Test]
    public function gotoPassHonorsResourceBudget(): void
    {
        $source = '<?php function f() { goto a; goto a; goto a; goto a; a: } goto b; goto b; b:';
        $ast = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);

        $totalTicks = 0;
        $probeBag = new DiagnosticBag();
        $probe = new ResourceBudget(
            limits: new ResourceLimits(
                cancellationProbe: static function () use (&$totalTicks): bool {
                    ++$totalTicks;

                    return false;
                },
            ),
            bag: $probeBag,
        );
        ControlFlowRules::checkGotos(ast: $ast, bag: $probeBag, budget: $probe);
        // One checkpoint per node the scan visits, a goto's name not among them,
        // and one per goto it validates: f, its body, its four gotos and its
        // label, the two outer gotos and their label, then those six gotos again.
        self::assertSame(16, $totalTicks);

        // Cancel strictly on the final checkpoint inside ControlFlowRules::validateGotos().
        $ticks = 0;
        $cutoff = max(1, $totalTicks - 1);
        $cancelBag = new DiagnosticBag();
        $cancelBudget = new ResourceBudget(
            limits: new ResourceLimits(
                cancellationProbe: static function () use (&$ticks, $cutoff): bool {
                    return ++$ticks > $cutoff;
                },
            ),
            bag: $cancelBag,
        );

        $this->expectException(ResourceExhausted::class);
        ControlFlowRules::checkGotos(ast: $ast, bag: $cancelBag, budget: $cancelBudget);
    }

    #[Test]
    public function scriptStructureChecksRunInTheWalkUnderABudget(): void
    {
        // Zend checks a declare before its body and the code after a braced
        // namespace after the statement's own errors (zend_compile_top_stmt()).
        $source = '<?php namespace A {} function f(void $x) {} declare(ticks=$y); echo 1;';
        $ast = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);

        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(limits: new ResourceLimits(cancellationProbe: static fn(): bool => false), bag: $bag);
        (new PhpTypeChecker())->check(ast: $ast, symbols: new SymbolTable(), bag: $bag, budget: $budget);
        self::assertSame(
            ['void cannot be used as a parameter type', 'declare(ticks) value must be a literal', 'No code may exist outside of namespace {}'],
            array_map(static fn($d): string => $d->message, $bag->errors()),
        );

        $ticks = 0;
        $cancelled = new DiagnosticBag();
        $cancel = new ResourceBudget(
            limits: new ResourceLimits(
                cancellationProbe: static function () use (&$ticks): bool {
                    return ++$ticks > 2;
                },
            ),
            bag: $cancelled,
        );

        $this->expectException(ResourceExhausted::class);
        (new PhpTypeChecker())->check(ast: $ast, symbols: new SymbolTable(), bag: $cancelled, budget: $cancel);
    }

    #[Test]
    public function checkerResetsStateAndReleasesAstAfterBudgetCancellation(): void
    {
        $nested = <<<'PHP'
            <?php
            namespace N;
            readonly class R {
                public int $p {
                    set {
                        while (true) {
                            try {
                                $fn = function (): never {
                                    return;
                                };
                            } finally {
                                $x = 1;
                            }
                        }
                    }
                }
            }
            PHP;
        $ast = (new PhpParser())->parse($nested, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);

        $checker = new PhpTypeChecker();
        $ticks = 0;
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(
            limits: new ResourceLimits(
                cancellationProbe: static function () use (&$ticks): bool {
                    return ++$ticks > 10;
                },
            ),
            bag: $bag,
        );

        $aborted = false;
        try {
            $checker->check(ast: $ast, symbols: new SymbolTable(), bag: $bag, budget: $budget);
        } catch (ResourceExhausted) {
            $aborted = true;
        }
        self::assertTrue($aborted);

        // Verify immediate AST release and scalar context reset via finally block
        $ref = new \ReflectionObject($checker);
        self::assertSame([], $ref->getProperty('classLikes')->getValue($checker));
        self::assertSame(0, $ref->getProperty('classFlags')->getValue($checker));
        self::assertFalse($ref->getProperty('inHook')->getValue($checker));
        self::assertNull($ref->getProperty('typeNames')->getValue($checker));
        self::assertSame([null, null], $ref->getProperty('relativeNames')->getValue($checker));
        self::assertSame(0, $ref->getProperty('classScope')->getValue($checker));
        self::assertSame(ControlFlowRules::RETURN_OUTSIDE, $ref->getProperty('returnKind')->getValue($checker));
        self::assertSame([], $ref->getProperty('staticVariables')->getValue($checker));
        self::assertNull($ref->getProperty('hookType')->getValue($checker));
        self::assertSame(0, $ref->getProperty('loopDepth')->getValue($checker));
        self::assertSame(-1, $ref->getProperty('finallyLoopDepth')->getValue($checker));

        // Reuse the same checker instance on a valid file that would fail if any flag leaked
        $cleanSource = '<?php class Plain { public $untyped; public function f() { return 1; } } $x = __PROPERTY__;';
        $cleanAst = (new PhpParser())->parse($cleanSource, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($cleanAst);

        $cleanBag = new DiagnosticBag();
        $checker->check(ast: $cleanAst, symbols: new SymbolTable(), bag: $cleanBag);
        self::assertSame([], $cleanBag->errors());
        $all = $cleanBag->all();
        self::assertCount(1, $all);
        self::assertSame(DiagnosticCode::MAGIC_PROPERTY_OUTSIDE, $all[0]->code);
    }

    #[Test]
    public function exactClassDispatchTargetsAreAllFinalAndComplete(): void
    {
        $const = new \ReflectionClassConstant(PhpTypeChecker::class, 'DISPATCH');
        /** @var array<class-string, int> $dispatch */
        $dispatch = $const->getValue();
        self::assertNotEmpty($dispatch);

        // 1. Every dispatch target is final => exact class lookup === instanceof.
        foreach (\array_keys($dispatch) as $className) {
            $rc = new \ReflectionClass($className);
            self::assertTrue($rc->isFinal(), "Dispatch target {$className} must be final for exact-class equivalence");
        }

        // 2. Every concrete AST node handled by any rule pass invoked from PhpTypeChecker::visit*
        //    is registered in DISPATCH (guarding against silent rule skips).
        $requiredTargets = [
            // Class-likes
            \KaririCode\Parser\Core\AST\Decl\ClassNode::class,
            \KaririCode\Parser\Core\AST\Decl\InterfaceNode::class,
            \KaririCode\Parser\Core\AST\Decl\TraitNode::class,
            \KaririCode\Parser\Core\AST\Decl\EnumNode::class,
            // Callables (FinalPromotionRules, LocalDeclarationRules, TypeDeclarationRules, ControlFlowRules)
            \KaririCode\Parser\Core\AST\Decl\FunctionNode::class,
            \KaririCode\Parser\Core\AST\Decl\MethodNode::class,
            \KaririCode\Parser\Core\AST\Expr\ClosureNode::class,
            \KaririCode\Parser\Core\AST\Expr\ArrowFunctionNode::class,
            \KaririCode\Parser\Core\AST\Decl\PropertyHookNode::class,
            // Members (ConstantExpressionRules, LocalDeclarationRules, TypeDeclarationRules, checkHooks)
            \KaririCode\Parser\Core\AST\Decl\PropertyNode::class,
            \KaririCode\Parser\Core\AST\Decl\ParamNode::class,
            \KaririCode\Parser\Core\AST\Decl\ClassConstantNode::class,
            \KaririCode\Parser\Core\AST\Decl\EnumCaseNode::class,
            \KaririCode\Parser\Core\AST\Stmt\ConstNode::class,
            // Control flow (ControlFlowRules)
            \KaririCode\Parser\Core\AST\Stmt\ReturnNode::class,
            \KaririCode\Parser\Core\AST\Expr\YieldNode::class,
            \KaririCode\Parser\Core\AST\Stmt\BreakNode::class,
            \KaririCode\Parser\Core\AST\Stmt\ContinueNode::class,
            \KaririCode\Parser\Core\AST\Stmt\SwitchNode::class,
            \KaririCode\Parser\Core\AST\Expr\MatchNode::class,
            \KaririCode\Parser\Core\AST\Stmt\WhileNode::class,
            \KaririCode\Parser\Core\AST\Stmt\DoWhileNode::class,
            \KaririCode\Parser\Core\AST\Stmt\ForStmtNode::class,
            \KaririCode\Parser\Core\AST\Stmt\ForEachNode::class,
            \KaririCode\Parser\Core\AST\Stmt\FinallyNode::class,
            \KaririCode\Parser\Core\AST\Stmt\TryCatchNode::class,
            // Leaf rules & feature detectors
            \KaririCode\Parser\Core\AST\Stmt\StaticVariableNode::class,
            \KaririCode\Parser\Core\AST\Expr\FunctionCallNode::class,
            \KaririCode\Parser\Core\AST\Expr\MethodCallNode::class,
            \KaririCode\Parser\Core\AST\Expr\StaticCallNode::class,
            \KaririCode\Parser\Core\AST\Expr\NewNode::class,
            \KaririCode\Parser\Core\AST\Decl\AttributeNode::class,
            \KaririCode\Parser\Core\AST\Stmt\CatchNode::class,
            \KaririCode\Parser\Core\AST\Stmt\DeclareNode::class,
            \KaririCode\Parser\Core\AST\Decl\NamespaceNode::class,
            \KaririCode\Parser\Core\AST\Decl\UseNode::class,
            \KaririCode\Parser\Core\AST\Expr\LiteralNode::class,
            \KaririCode\Parser\Core\AST\Expr\PartialApplicationNode::class,
            \KaririCode\Parser\Core\AST\Stmt\GotoNode::class,
            \KaririCode\Parser\Core\AST\Stmt\LabelNode::class,
            // Constant evaluation and class names (ConstantFolding, ClassNameRules)
            \KaririCode\Parser\Core\AST\Expr\TernaryNode::class,
            \KaririCode\Parser\Core\AST\Expr\CoalesceNode::class,
            \KaririCode\Parser\Core\AST\Expr\ClassConstAccessNode::class,
            \KaririCode\Parser\Core\AST\Decl\TraitUseNode::class,
            \KaririCode\Parser\Core\AST\Expr\BinaryNode::class,
        ];

        $sortedExpected = $requiredTargets;
        $sortedActual = \array_keys($dispatch);
        \sort($sortedExpected);
        \sort($sortedActual);
        self::assertSame($sortedExpected, $sortedActual);
    }

    /**
     * Verifies our fixture acceptance expectations against the installed Zend
     * compiler in a single batched `php -n -l` process without invoking
     * PhpParser, so mutation testing never executes external subprocesses.
     */
    #[Test]
    public function installedZendMatchesExpectedVerdicts(): void
    {
        $is84 = PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 80500;
        $is85 = PHP_VERSION_ID >= 80500 && PHP_VERSION_ID < 80600;
        $is86 = PHP_VERSION_ID >= 80600 && PHP_VERSION_ID < 80700;

        if (!$is84 && !$is85 && !$is86) {
            self::markTestSkipped('Zend oracle requires PHP 8.4–8.6.');
        }

        $cases = [
            // [source, expectedValidOnCurrentZend]
            'strict_types valid' => ['<?php declare(strict_types=1);', true],
            'strict_types hex' => ['<?php declare(strict_types=0x1);', true],
            'strict_types after shebang' => ["#!/usr/bin/env php\n<?php declare(strict_types=1);", true],
            'strict_types after ticks' => ['<?php declare(ticks=1); declare(strict_types=1);', true],
            'strict_types after html' => ['hello <?php declare(strict_types=1);', false],
            'strict_types after nop' => ['<?php ; declare(strict_types=1);', !$is84],
            'strict_types block mode' => ['<?php declare(strict_types=1) { echo 1; }', false],
            'strict_types value 2' => ['<?php declare(strict_types=2);', false],
            'strict_types unary +1' => ['<?php declare(strict_types=+1);', false],
            'strict_types inside namespace' => ['<?php namespace A { declare(strict_types=1); }', false],
            'namespace after stmt' => ['<?php $x = 1; namespace A;', false],
            'mixed namespaces' => ['<?php namespace A; namespace B {}', false],
            'code outside braced namespace' => ['<?php namespace A {} echo 1;', false],
            'halt after braced namespace (ns_080)' => ['<?php namespace A { echo "hi"; } __HALT_COMPILER(); namespace unprocessed { echo 1; } ?>data', true],
            'halt after multiple namespaces (bug70164)' => ['<?php namespace { echo __COMPILER_HALT_OFFSET__; } namespace Foo { echo \__COMPILER_HALT_OFFSET__; } __halt_compiler(); ?>', true],
            'halt with closing tag' => ['<?php namespace A {} __halt_compiler() ?>data', true],
            'halt without namespace' => ['<?php __halt_compiler(); data', true],
            'ordinary code before halt still invalid' => ['<?php namespace A {} echo 1; __halt_compiler();', false],
            'declare ticks before braced ns valid' => ['<?php declare(ticks=1); namespace A {}', true],
            'declare ticks after braced ns' => ['<?php namespace A {} declare(ticks=1);', false],
            'declare ticks between braced ns' => ['<?php namespace A {} declare(ticks=1); namespace B {}', false],
            'declare strict after braced ns' => ['<?php namespace A {} declare(strict_types=1);', false],
            'enum property' => ['<?php enum E { public int $x; }', false],
            'enum static property' => ['<?php enum E { public static int $x; }', false],
            'unit enum case value' => ['<?php enum E { case A = 1; }', false],
            'backed enum missing value' => ['<?php enum E: int { case A; }', false],
            'enum invalid backing float' => ['<?php enum E: float { case A = 1.0; }', false],
            'enum duplicate case' => ['<?php enum E { case A; case A; }', false],
            'enum case distinct valid' => ['<?php enum E { case A; case a; }', true],
            'this parameter' => ['<?php function f($this) {}', false],
            'auto-global parameter' => ['<?php function f($_GET) {}', false],
            'duplicate parameter' => ['<?php function f($a, $a) {}', false],
            'variadic not last' => ['<?php function f(...$a, $b) {}', false],
            'variadic with default' => ['<?php function f(...$a = []) {}', false],
            'promoted outside ctor' => ['<?php class C { public function f(public int $x) {} }', false],
            'promoted in abstract ctor' => ['<?php abstract class C { abstract public function __construct(public int $x); }', false],
            'promoted variadic' => ['<?php class C { public function __construct(public int ...$x) {} }', false],
            'promoted readonly default valid' => ['<?php class C { public function __construct(public readonly int $x = 1) {} }', true],
            'catch $this' => ['<?php try {} catch (Exception $this) {}', false],
            'positional after named' => ['<?php f(a: 1, 2);', false],
            'unpack after named' => ['<?php f(a: 1, ...$a);', false],
            'attribute positional after named' => ['<?php #[Attr(a: 1, 2)] class C {}', false],
            'first-class callable valid' => ['<?php f(...);', true],
            'abstract final class' => ['<?php abstract final class C {}', false],
            'abstract final method' => ['<?php abstract class C { abstract final public function f(); }', false],
            'private final const' => ['<?php class C { private final const A = 1; }', false],
            'interface private const' => ['<?php interface I { private const A = 1; }', false],
            'interface property no hook' => ['<?php interface I { public int $x; }', false],
            'interface hooked prop valid' => ['<?php interface I { public int $x { get; } }', true],
            'abstract prop no hook' => ['<?php abstract class C { abstract public int $x; }', false],
            'static readonly prop' => ['<?php class C { public static readonly int $x; }', false],
            'readonly class static prop' => ['<?php readonly class C { public static int $x; }', false],
            'readonly untyped prop' => ['<?php class C { public readonly $x; }', false],
            'readonly prop default' => ['<?php class C { public readonly int $x = 1; }', $is86],
            'static asym vis' => ['<?php class C { public private(set) static int $x; }', !$is84],
            'duplicate const' => ['<?php class C { const A = 1; const A = 2; }', false],
            'duplicate property' => ['<?php class C { public int $a; public int $a; }', false],
            'promoted collides explicit' => ['<?php class C { public int $a; public function __construct(public int $a) {} }', false],
            'nullable mixed' => ['<?php function f(?mixed $x) {}', false],
            'nullable null' => ['<?php function f(?null $x) {}', false],
            'duplicate union' => ['<?php function f(int|INT $x) {}', false],
            'iterable array union' => ['<?php function f(iterable|array $x) {}', false],
            'true false union' => ['<?php function f(true|false $x) {}', false],
            'void param' => ['<?php function f(void $x) {}', false],
            'callable prop' => ['<?php class C { public callable $x; }', false],
            'callable const' => ['<?php class C { const callable X = 1; }', false],
            'qualified builtin' => ['<?php function f(\int $x) {}', false],
            'self outside class' => ['<?php function f(self $x) {}', false],
            'nested fn self return' => ['<?php class C { function m() { function g(): self {} } }', false],
            'nested fn static return' => ['<?php class C { function m() { function g(): static {} } }', false],
            'nested fn parent return' => ['<?php class B extends A { function m() { function g(): parent {} } }', false],
            'nested arrow self return valid' => ['<?php class C { function m() { return fn (): self => $this; } }', true],
            'parent no parent' => ['<?php class C { function f(parent $x) {} }', false],
            'parent in trait valid' => ['<?php trait T { function f(parent $x): static {} }', true],
            'intersection builtin' => ['<?php function f(int&X $x) {}', false],
            'intersection duplicate' => ['<?php function f(A&a $x) {}', false],
            'intersection self' => ['<?php class C { function f(self&Countable $x) {} }', !$is84],
            'intersection static' => ['<?php class C { function f(): static&Countable {} }', false],
            'DNF duplicate sets' => ['<?php function f((A&B)|(B&A) $x) {}', false],
            'DNF subset right' => ['<?php function f((A&B)|(A&B&C) $x) {}', false],
            'DNF subset left' => ['<?php function f((A&B&C)|(A&B) $x) {}', false],
            'DNF subset reordered' => ['<?php function f((A&B)|(C&A&B) $x) {}', false],
            'DNF redundant subset' => ['<?php function f((A&B)|A $x) {}', false],
            'DNF distinct valid' => ['<?php function f((A&B)|(A&C)|null $x) {}', true],
            'DNF distinct sizes valid' => ['<?php function f((A&B&C)|(A&D) $x) {}', true],
            'never return' => ['<?php function f(): never { return; }', false],
            'never yield' => ['<?php function f(): never { yield 1; }', false],
            'void return value' => ['<?php function f(): void { return 1; }', false],
            'void yield' => ['<?php function f(): void { yield 1; }', false],
            'void arrow int' => ['<?php $f = fn (): void => 1;', false],
            'void arrow call' => ['<?php $f = fn (): void => foo();', false],
            'never arrow int valid' => ['<?php $f = fn (): never => 1;', true],
            'never arrow yield' => ['<?php $f = fn (): never => yield 1;', false],
            'set hook return value' => ['<?php class C { public int $x { set { return 1; } } }', false],
            'break outside loop' => ['<?php break;', false],
            'break 0' => ['<?php while (true) { break 0; }', false],
            'break depth exceeded' => ['<?php while (true) { break 2; }', false],
            'break out of finally' => ['<?php while (true) { try {} finally { break; } }', false],
            'break inside loop in finally valid' => ['<?php try {} finally { while (true) { break; } }', true],
            'duplicate switch default' => ['<?php switch ($x) { default: break; default: break; }', false],
            'duplicate match default' => ['<?php match ($x) { default => 1, default => 2 };', false],
            'goto undefined label' => ['<?php goto missing;', false],
            'duplicate label' => ['<?php a: a:', false],
            'goto into loop' => ['<?php goto a; while (true) { a: break; }', false],
            'goto out of finally' => ['<?php try {} finally { goto a; } a:', false],
            'goto into finally' => ['<?php goto a; try {} finally { a: }', false],
            'goto inside finally valid' => ['<?php try {} finally { goto a; a: }', true],
            'goto into an if block valid' => ['<?php goto a; if (true) { a: }', true],
            'goto between loops around a finally' => ['<?php while (true) { goto a; } try {} finally {} while (true) { a: break; }', false],
            'goto into a nested finally' => ['<?php try {} finally { goto a; try {} finally { a: } }', false],
            'goto between finally blocks around a loop' => ['<?php try {} finally { goto a; } while (true) { break; } try {} finally { a: }', false],
            'duplicate label in a loop' => ['<?php a: while (true) { a: break; } goto a;', false],
            'goto out of a method' => ['<?php class C { function m() { goto a; } } a:', false],
            'goto out of a closure' => ['<?php $f = function () { goto a; }; a:', false],
            'goto out of a property hook' => ['<?php class C { public $p { get { goto a; } } } a:', false],
            'nullable void return type' => ['<?php function f(): ?void { return 1; }', false],
            'nullable never return type' => ['<?php function f(): ?never { return 1; }', false],
            'typed constant mismatch' => ['<?php class C { const int X = "s"; }', false],
            'typed property mismatch' => ['<?php class C { public true $x = false; }', false],
            'typed parameter mismatch' => ['<?php function f(int $a = [1, 2]) {}', false],
            'typed deferred array' => ['<?php function f(int $a = [1, VALUE]) {}', true],
            'typed promoted null' => ['<?php class C { function __construct(public int $x = null) {} }', false],
            'typed widening' => ['<?php class C { const float X = 1; }', true],
            'attribute argument unpack' => ['<?php #[A(...[1, 2])] class C {}', false],
            'attribute dynamic reference' => ['<?php #[A(a->b::c)] function f() {}', false],
            'attribute literal reference' => ['<?php #[A(("A")::X)] class C {}', true],
            'attribute abstract class' => ['<?php #[Attribute] abstract class Demo {}', $is84],
            'attribute enum' => ['<?php #[Attribute] enum Demo {}', $is84],
            'attribute interface' => ['<?php #[Attribute] interface Demo {}', $is84],
            'attribute trait' => ['<?php #[Attribute] trait Demo {}', $is84],
            'attribute constant' => ['<?php #[Attribute] const EXAMPLE = 1;', false],
            'attribute delayed interface' => ['<?php #[Attribute, DelayedTargetValidation] interface Demo {}', true],
            'attribute delayed constant' => ['<?php #[DelayedTargetValidation, Attribute] const X = 1;', !$is84],
            'Override on class' => ['<?php #[\Override] class C {}', false],
            'Deprecated on trait' => ['<?php #[\Deprecated] trait T {}', !$is84],
            'Deprecated on class' => ['<?php #[\Deprecated] class C {}', false],
            'Deprecated on class delayed' => ['<?php #[\DelayedTargetValidation, \Deprecated] class C {}', !$is84],
            'AllowDynamicProperties on interface' => ['<?php #[\AllowDynamicProperties] interface I {}', false],
            'AllowDynamicProperties on readonly' => ['<?php #[\AllowDynamicProperties] readonly class C {}', false],
            'SensitiveParameter on method' => ['<?php class C { #[\SensitiveParameter] function f() {} }', false],
            'ReturnTypeWillChange on class' => ['<?php #[\ReturnTypeWillChange] class C {}', false],
            'NoDiscard on class' => ['<?php #[\NoDiscard] class C {}', $is84],
            'Override on property with parent' => ['<?php class A { public int $x; } class B extends A { #[\Override] public int $x; }', !$is84],
            'object or class' => ['<?php function f(object|Foo $x) {}', false],
            'object or self' => ['<?php class C { function f(object|self $x) {} }', false],
            'object or DNF' => ['<?php function f(object|(A&B) $x) {}', false],
            'object or null valid' => ['<?php function f(object|null $x) {}', true],
            'object or iterable valid' => ['<?php function f(object|iterable $x) {}', true],
            'iterable or Traversable root' => ['<?php function f(iterable|Traversable $x) {}', false],
            'iterable or fq Traversable ns' => ['<?php namespace N; function f(iterable|\Traversable $x) {}', false],
            'iterable or unq Traversable ns valid' => ['<?php namespace N; function f(iterable|Traversable $x) {}', true],
            'repeated Override' => ['<?php class A { function m() {} } class B extends A { #[\Override, \Override] function m() {} }', false],
            'repeated Deprecated' => ['<?php #[\Deprecated, \Deprecated] function f() {}', false],
            'repeated AllowDynamicProperties' => ['<?php #[\AllowDynamicProperties, \AllowDynamicProperties] class C {}', false],
            'repeated SensitiveParameter' => ['<?php function f(#[\SensitiveParameter, \SensitiveParameter] $x) {}', false],
            'repeated ReturnTypeWillChange' => ['<?php class C { #[\ReturnTypeWillChange, \ReturnTypeWillChange] function m() {} }', false],
            'repeated NoDiscard' => ['<?php #[\NoDiscard, \NoDiscard] function f() {}', $is84],
            'repeated DelayedTargetValidation' => ['<?php #[\DelayedTargetValidation, \DelayedTargetValidation] class C {}', $is84],
            'repeated Deprecated with DelayedTargetValidation' => ['<?php #[\DelayedTargetValidation, \Deprecated, \Deprecated] class C {}', false],
            'class constant of new' => ['<?php class K { const X = (new A)::C; }', false],
            'class constant of a closure' => ['<?php const X = (static function () {})::C;', false],
            'class constant of a callable' => ['<?php const X = strlen(...)::C;', false],
            'class constant of a string cast' => ["<?php const X = ((string) 'A')::C;", !$is84],
            'dynamic member of static' => ["<?php class K { const X = static::{'C'}; }", false],
            'class constant of a folded offset' => ["<?php const X = ['A'][0]::C;", true],
            'class constant of a kept branch' => ["<?php const X = (PHP_INT_SIZE ? 'A' : new B)::C;", true],
            'class constant of a decided condition' => ["<?php const X = (PHP_INT_SIZE || new A ? 'A' : 'B')::C;", true],
            'class constant of a dropped operand' => ["<?php const X = (false && \$x ? 'A' : 'B')::C;", true],
        ];

        $cases += self::lexicalTypeCases($is84 ? PhpVersion::Php84 : ($is85 ? PhpVersion::Php85 : PhpVersion::Php86));

        $dir = \sys_get_temp_dir() . '/parser-semantic-zend-' . \bin2hex(\random_bytes(6));
        self::assertTrue(\mkdir($dir));
        /** @var array<string, array{string, bool}> $paths */
        $paths = [];

        try {
            foreach ($cases as $label => [$source, $expectedValid]) {
                $path = $dir . '/' . \count($paths) . '.php';
                self::assertSame(\strlen($source), \file_put_contents($path, $source));
                $paths[$path] = [$label, $expectedValid];
            }

            $actual = self::lintFiles(\array_keys($paths));
            foreach ($paths as $path => [$label, $expectedValid]) {
                self::assertArrayHasKey($path, $actual, "Missing Zend verdict for {$label}");
                self::assertSame($expectedValid, $actual[$path], "Zend verdict mismatch for {$label}");
            }
        } finally {
            self::removeTempFiles(\array_keys($paths), $dir);
        }
    }

    /**
     * @param list<string> $paths
     * @return array<string, bool>
     */
    private static function lintFiles(array $paths): array
    {
        $output = [];
        \exec(
            \escapeshellarg(PHP_BINARY) . ' -n -l ' . \implode(' ', \array_map(\escapeshellarg(...), $paths)) . ' 2>&1',
            $output,
        );

        $verdicts = [];
        foreach ($output as $line) {
            if (\str_starts_with($line, 'No syntax errors detected in ')) {
                $verdicts[\substr($line, 29)] = true;
            } elseif (\str_starts_with($line, 'Errors parsing ')) {
                $verdicts[\substr($line, 15)] = false;
            }
        }

        return $verdicts;
    }

    /** @param list<string> $paths */
    private static function removeTempFiles(array $paths, string $dir): void
    {
        foreach ($paths as $path) {
            if (\is_file($path)) {
                \unlink($path);
            }
        }
        if (\is_dir($dir)) {
            \rmdir($dir);
        }
    }

    #[Test]
    public function catchKeywordNameDoesNotAcquireTypeDiagnostic(): void
    {
        $source = '<?php try {} catch (mixed|Exception $e) {}';
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $target) {
            $plain = (new PhpParser())->parse($source, new ParseConfig(targetVersion: $target));
            $checked = $parser->parse($source, new ParseConfig(targetVersion: $target));
            $plainCodes = array_map(static fn($d): int => $d->code, $plain->diagnostics->errors());
            $checkedCodes = array_map(static fn($d): int => $d->code, $checked->diagnostics->errors());
            self::assertSame($plainCodes, $checkedCodes);
            self::assertNotContains(DiagnosticCode::INVALID_DECLARATION_TYPE, $checkedCodes);
        }
    }

    /** @param array<string, array{string, ?int, ?string}> $cases */
    private function assertAllTargets(array $cases): void
    {
        foreach ($cases as $label => [$source, $expected, $message]) {
            foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $target) {
                $expectedText = $target === PhpVersion::Php84 && $message !== null
                    ? str_replace('#[\AllowDynamicProperties]', '#[AllowDynamicProperties]', $message)
                    : $message;
                $this->assertTarget($source, $target, $expected, $expectedText, $label);
            }
        }
    }

    private function assertTarget(
        string $source,
        PhpVersion $target,
        ?int $expected,
        ?string $expectedMessage = null,
        string $label = '',
    ): void {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $result = $parser->parse($source, new ParseConfig(targetVersion: $target));
        $errors = $result->diagnostics->errors();
        $codes = array_map(static fn($d): int => $d->code, $errors);
        $context = $target->name . ($label !== '' ? " [{$label}]" : '') . ': ' . $source;

        if ($expected === null) {
            self::assertSame([], $codes, $context);

            return;
        }

        self::assertContains($expected, $codes, $context);
        if ($expectedMessage !== null) {
            $matching = array_values(array_filter($errors, static fn($d): bool => $d->code === $expected));
            self::assertCount(1, $matching, $context);
            self::assertSame($expectedMessage, $matching[0]->message, $context);
        }
    }
}
