<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Decl\ClassNode;
use KaririCode\Parser\AST\Decl\PropertyNode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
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
    public function testRuleMatchesCompiler(string $code, ?string $expected): void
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
        ];
    }

    #[DataProvider('anonymousClasses')]
    public function testAnAnonymousClassIsNamedAsZendNamesIt(string $code, string $message): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse("<?php {$code}", new ParseConfig(targetVersion: PhpVersion::Php84));

        self::assertSame([$message], array_map(static fn($d): string => $d->message, $result->diagnostics->errors()));
    }

    public function testHooksAndAsymmetricVisibilityAreModelled(): void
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
