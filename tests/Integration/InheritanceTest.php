<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\Inheritance\ClassShape;
use KaririCode\Parser\Core\Semantic\Inheritance\ClassTable;
use KaririCode\Parser\Core\Semantic\Inheritance\Inheritance;
use KaririCode\Parser\Core\Semantic\Inheritance\InternalClasses;
use KaririCode\Parser\Core\Semantic\Inheritance\MemberShape;
use KaririCode\Parser\Core\Semantic\Inheritance\MethodShape;
use KaririCode\Parser\Core\Semantic\Inheritance\Variance;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Tests\CaseBatches;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Compile-time linking (ADR-018) ───────────────────────────────────
//
// Each target version reports what Zend reports linking a source's
// classes while it compiles it: the first fatal error and the
// deprecations. The shared fixtures record Zend 8.4, 8.5 and 8.6; the
// installed Zend 8.4 or 8.5 lints the whole set again, Zend 8.6 runs
// tools/quality/inheritance-oracle.php check. Only fixed snippets are
// linted, never executed.

final class InheritanceTest extends TestCase
{
    /**
     * @return array<string, array{string, array{?string, list<string>}, array{?string, list<string>}, array{?string, list<string>}}>
     *         source; the first error and the sorted deprecations of Zend 8.4, 8.5 and 8.6
     */
    public static function cases(): array
    {
        /** @var array<string, array{string, array{?string, list<string>}, array{?string, list<string>}, array{?string, list<string>}}> */
        return require __DIR__ . '/../Fixture/inheritance-cases.php';
    }

    /**
     * @return array<string, array{array<string, array{string, array{?string, list<string>}, array{?string, list<string>}, array{?string, list<string>}}>}>
     *         eight cases a data set (CaseBatches)
     */
    public static function batches(): array
    {
        return CaseBatches::of(self::cases(), 8);
    }

    /** @param array<string, array{string, array{?string, list<string>}, array{?string, list<string>}, array{?string, list<string>}}> $cases */
    #[DataProvider('batches')]
    #[Test]
    public function eachTargetVersionReportsWhatZendReportsLinkingTheClasses(array $cases): void
    {
        $wrong = [];

        foreach ($cases as $id => [$body, $php84, $php85, $php86]) {
            $parser   = new PhpParser(new NameBinder(), new PhpTypeChecker());
            $verdicts = [];

            // Zend stops at its first error, and so does the linking: no other error follows it.
            foreach ([[PhpVersion::Php84, $php84], [PhpVersion::Php85, $php85], [PhpVersion::Php86, $php86]] as [$version, [$error, $deprecations]]) {
                $verdicts[$version->name] = [[$error === null ? [] : [$error], $deprecations], self::verdict($parser, $body, new ParseConfig(targetVersion: $version))];
            }

            $verdicts['budgeted route'] = [[$php86[0] === null ? [] : [$php86[0]], $php86[1]], self::verdict($parser, $body, new ParseConfig(limits: new ResourceLimits(), targetVersion: PhpVersion::Php86))];
            $wrong += CaseBatches::mismatches($id, $body, $verdicts);
        }

        self::assertSame([], $wrong);
    }

    /**
     * @return array<string, array{string, int, string}> source; the line the diagnostic starts on; its message
     */
    public static function positions(): array
    {
        return [
            // Where Zend reports it: the overriding method, or the method or property it declares ...
            'method' => ["<?php\nclass A {\n    function f(int \$x) {}\n}\nclass B extends A\n{\n    public function g() {}\n\n    function f(string \$x) {}\n}\n", 9, 'Declaration of B::f(string $x) must be compatible with A::f(int $x)'],
            'deprecation' => ["<?php\nclass Z extends DateTimeZone\n{\n    public function g() {}\n\n    public function getName() {}\n}\n", 6, 'Return type of Z::getName() should either be compatible with DateTimeZone::getName(): string, or the #[\\ReturnTypeWillChange] attribute should be used to temporarily suppress the notice'],
            'override method' => ["<?php\nclass A {\n    function g() {}\n\n    #[\\Override]\n    function f() {}\n}\n", 6, 'A::f() has #[\\Override] attribute, but no matching parent method exists'],
            'method declaration' => ["<?php\nclass A {\n    function g() {}\n    abstract function f();\n}\n", 4, 'Class A declares abstract method f() and must therefore be declared abstract'],
            'property declaration' => ["<?php\nclass A {\n    function g() {}\n    public private(set) \$p;\n}\n", 4, 'Property with asymmetric visibility A::$p must have type'],
            'promoted declaration' => ["<?php\nclass A {\n    function __construct(\n        int \$a,\n        public private(set) \$p,\n    ) {}\n}\n", 5, 'Property with asymmetric visibility A::$p must have type'],
            // ... or the class ...
            'final class' => ["<?php\nfinal class A {}\n\nclass B\n    extends A\n{\n}\n", 4, 'Class B cannot extend final class A'],
            'abstract left' => ["<?php\nabstract class A {\n    abstract function f();\n}\n\nclass B extends A\n{\n    function g() {}\n}\n", 6, 'Class B contains 1 abstract method and must therefore be declared abstract or implement the remaining method (A::f)'],
            // ... where the parser spans the member at fault, which Zend reports on the line of the class (5, 5, 3 and 3).
            'property' => ["<?php\nclass A {\n    public int \$p;\n}\nclass B extends A {\n    function g() {}\n    public string \$p;\n}\n", 7, 'Type of B::$p must be int (as in class A)'],
            'constant' => ["<?php\nclass A {\n    const int C = 1;\n}\nclass B extends A {\n\n    const string C = 'x';\n}\n", 7, 'Type of B::C must be compatible with A::C of type int'],
            'override hook' => ["<?php\nclass A {\n    function g() {}\n    public int \$p {\n        #[\\Override] get => 1;\n    }\n}\n", 5, 'A::$p::get() has #[\\Override] attribute, but no matching parent method exists'],
            'override property' => ["<?php\nclass A {}\nclass B extends A {\n    function g() {}\n    #[\\Override]\n    public int \$p;\n}\n", 6, 'B::$p has #[\\Override] attribute, but no matching parent property exists'],
            'hooked property' => ["<?php\nclass P { public int \$p { get => 1; } }\nclass A extends P\n{\n    public int \$q;\n    public int \$p = 3 { get => 1; }\n}\n", 6, 'Cannot specify default value for virtual hooked property A::$p'],
            'Override on a property in PHP 8.4' => ["<?php\nclass A {\n    function g() {}\n    #[\\Override]\n    public int \$p;\n}\n", 5, 'Attribute "Override" cannot target property (allowed targets: method)'],
        ];
    }

    #[DataProvider('positions')]
    #[Test]
    public function eachDiagnosticStartsWhereItsCauseIs(string $source, int $line, string $message): void
    {
        $version     = \str_contains($message, 'cannot target') ? PhpVersion::Php84 : PhpVersion::Php86;
        $diagnostics = \array_values(\array_filter(
            (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source, new ParseConfig(targetVersion: $version))->diagnostics->all(),
            static fn($diagnostic): bool => $diagnostic->code === DiagnosticCode::INCOMPATIBLE_INHERITANCE || $diagnostic->code === DiagnosticCode::DEPRECATED_SYNTAX,
        ));

        self::assertCount(1, $diagnostics);
        self::assertSame([$line, $message], [$diagnostics[0]->span->start->line, $diagnostics[0]->message]);
    }

    #[Test]
    public function emptyChildTablesPreserveOrderScopeAndCopyOnWriteIsolation(): void
    {
        $version = PhpVersion::Php86;
        $bag = new DiagnosticBag();
        $inheritance = new Inheritance(bag: $bag, variance: new Variance(classes: new ClassTable(new InternalClasses($version)), closures: true), version: $version);
        $parent = new ClassShape(name: 'ParentShape', flags: 0, parentName: null, interfaceNames: []);
        $left = new ClassShape(name: 'LeftShape', flags: 0, parentName: $parent->name, interfaceNames: []);
        $right = new ClassShape(name: 'RightShape', flags: 0, parentName: $parent->name, interfaceNames: []);
        $method = new MethodShape(name: 'Z', scope: $parent, flags: 0, params: [], required: 0, returnType: null);
        $privateMethod = new MethodShape(name: 'A', scope: $parent, flags: MethodShape::PRIVATE, params: [], required: 0, returnType: null);
        $property = new MemberShape(name: 'z', scope: $parent, flags: 0, type: null);
        $privateProperty = new MemberShape(name: 'a', scope: $parent, flags: MethodShape::PRIVATE, type: null);
        $parent->methods = ['z' => $method, 'a' => $privateMethod];
        $parent->properties = ['z' => $property, 'a' => $privateProperty];
        $parent->constants = [
            'Visible' => new MemberShape(name: 'Visible', scope: $parent, flags: 0, type: null),
            'Hidden' => new MemberShape(name: 'Hidden', scope: $parent, flags: MethodShape::PRIVATE, type: null),
        ];

        $inheritance->inherit(class: $left, parent: $parent, checked: false);
        $inheritance->inherit(class: $right, parent: $parent, checked: true);

        self::assertSame($parent->methods, $left->methods);
        self::assertSame($parent->properties, $left->properties);
        self::assertSame($parent->methods, $right->methods);
        self::assertSame($parent->properties, $right->properties);
        self::assertSame(['Visible' => $parent->constants['Visible']], $left->constants);
        self::assertSame($parent, $left->methods['z']->scope);
        self::assertSame($parent, $left->properties['a']->scope);

        unset($left->methods['z'], $left->properties['a']);
        self::assertSame(['a'], \array_keys($left->methods));
        self::assertSame(['z'], \array_keys($left->properties));
        self::assertSame(['z' => $method, 'a' => $privateMethod], $parent->methods);
        self::assertSame(['z' => $property, 'a' => $privateProperty], $parent->properties);
        self::assertSame($parent->methods, $right->methods);
        self::assertSame($parent->properties, $right->properties);
        self::assertSame([], $bag->all());
    }

    #[Test]
    public function nothingIsLinkedInASourceThatDoesNotParse(): void
    {
        $parser  = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $classes = '<?php class A { function f(int $x) {} } class B extends A { function f(string $x) {} } ';

        foreach (['$x = ;' => PassKind::Parse, '/* open' => PassKind::Lex] as $tail => $pass) {
            $errors = $parser->parse($classes . $tail)->diagnostics->errors();

            self::assertNotSame([], $errors);
            self::assertSame([$pass], \array_values(\array_unique(\array_map(static fn($error): PassKind => $error->pass, $errors), \SORT_REGULAR)), $tail);
        }
    }

    #[Test]
    public function aClassWithAnErrorInsideIsNotLinked(): void
    {
        // Zend stops at the hook without a body while it compiles B, before it links B.
        $errors = (new PhpParser(new NameBinder(), new PhpTypeChecker()))
            ->parse('<?php class A { function f(int $x) {} } class B extends A { public int $p { get; } function f(string $x) {} }')
            ->diagnostics->errors();

        self::assertSame([DiagnosticCode::ABSTRACT_HOOK_IN_CONCRETE], \array_map(static fn($error): int => $error->code, $errors));
    }

    #[Test]
    public function linkingLeavesNoCyclesForTheCollector(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $source = '<?php abstract class A { abstract function f(int $x): int; function g(): static { return $this; } public int $p { get => 1; } } '
            . 'class B extends A { function f(int $x, string $y = "a"): int { return 1; } } class C extends ArrayIterator { function count(): int { return 0; } }';

        \gc_collect_cycles();

        for ($i = 0; $i < 20; ++$i) {
            $parser->parse($source);
        }

        // The classes and their members refer to one another until the tree is linked.
        self::assertSame(0, \gc_collect_cycles());
    }

    #[Test]
    public function withoutTheTypeCheckerNothingIsLinked(): void
    {
        $result = (new PhpParser())->parse('<?php class A { final function f() {} } class B extends A { function f() {} }', new ParseConfig(bind: false, typeCheck: false));

        self::assertSame([], $result->diagnostics->errors());
    }

    #[Test]
    public function theInstalledZendReportsWhatTheFixturesRecord(): void
    {
        if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80600) {
            self::markTestSkipped('Zend 8.4 and 8.5 lint here; tools/quality/inheritance-oracle.php check lints Zend 8.6.');
        }

        $column = PHP_VERSION_ID >= 80500 ? 2 : 1;
        $dir    = \sys_get_temp_dir() . '/parser-inheritance-' . \bin2hex(\random_bytes(6));
        self::assertTrue(\mkdir($dir));
        $paths = [];

        try {
            foreach (self::cases() as $id => $case) {
                $path   = $dir . '/' . \count($paths) . '.php';
                $source = '<?php ' . $case[0];
                self::assertSame(\strlen($source), \file_put_contents($path, $source));
                $paths[$path] = [$id, $case[$column]];
            }

            $output = [];
            \exec(\escapeshellarg(PHP_BINARY) . ' -n -d error_reporting=-1 -d display_errors=1 -l ' . \implode(' ', \array_map(\escapeshellarg(...), \array_keys($paths))) . ' 2>&1', $output);
            $verdicts = [];

            foreach ($output as $line) {
                if (\preg_match('/\A(Fatal error|Deprecated): (.*) in (\S+) on line \d+\z/', $line, $m) !== 1) {
                    continue;
                }

                if ($m[1] === 'Deprecated') {
                    $verdicts[$m[3]][1][] = (string) \preg_replace('/\A(?:\S+::)?\S*\(\): /', '', $m[2]);
                } else {
                    $verdicts[$m[3]][0] ??= $m[2];
                }
            }

            foreach ($paths as $path => [$id, $expected]) {
                $deprecations = $verdicts[$path][1] ?? [];
                \sort($deprecations);
                self::assertSame($expected, [$verdicts[$path][0] ?? null, $deprecations], $id);
            }
        } finally {
            foreach (\array_keys($paths) as $path) {
                \unlink($path);
            }

            \rmdir($dir);
        }
    }

    /** @return array{list<string>, list<string>} every error and the sorted deprecations */
    private static function verdict(PhpParser $parser, string $body, ParseConfig $config): array
    {
        $result       = $parser->parse('<?php ' . $body, $config);
        $deprecations = [];

        foreach ($result->diagnostics->all() as $diagnostic) {
            if ($diagnostic->code === DiagnosticCode::DEPRECATED_SYNTAX) {
                $deprecations[] = $diagnostic->message;
            }
        }

        \sort($deprecations);

        return [\array_map(static fn($error): string => $error->message, $result->diagnostics->errors()), $deprecations];
    }
}
