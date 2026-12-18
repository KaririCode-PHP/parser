<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\ResourceExhausted;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Core\Semantic\SymbolTable;
use KaririCode\Parser\ValueObject\Diagnostic;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What PhpTypeChecker decides that no other test pinned: the type of a set
 * hook's parameter against the property's, a hook's body checked as a
 * method body of its class, partial application checked for PHP 8.6 only,
 * the class names `self` and `parent` stand for from PHP 8.5, a finally
 * block checked once, the names of a namespace ending with it, the budget
 * polled at each node, and every pass run under a budget. Where Zend 8.4
 * compiles the source, the expected verdict matches `php -l` of PHP 8.4.28.
 * The full gate left these PhpTypeChecker.php mutants escaped
 * (docs/quality/mutation-escaped-record-wave-1.md).
 */
final class MutationTypeCheckerEdgesTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function setHookParameters(): iterable
    {
        $error = static fn(int $start, int $end): string => "Type of parameter \$v of hook B::\$x::set must be compatible with property type @{$start}-{$end}";

        yield 'an untyped parameter of a typed property' => ['<?php class B { public int $x { set($v) {} } }', [$error(36, 38)]];
        yield 'a typed parameter of an untyped property' => ['<?php class B { public $x { set(int $v) {} } }', [$error(32, 38)]];
        yield 'an untyped parameter of an untyped property' => ['<?php class B { public $x { set($v) {} } }', []];
        yield 'iterable does not take int' => ['<?php class B { public int $x { set(iterable $v) {} } }', [$error(36, 47)]];
        yield 'int does not take array' => ['<?php class B { public array $x { set(int $v) {} } }', [$error(38, 44)]];
        yield 'iterable takes array' => ['<?php class B { public array $x { set(iterable $v) {} } }', []];
        yield 'bool does not take int' => ['<?php class B { public int $x { set(bool $v) {} } }', [$error(36, 43)]];
        yield 'bool takes true' => ['<?php class B { public true $x { set(bool $v) {} } }', []];
        yield 'mixed takes int' => ['<?php class B { public int $x { set(mixed $v) {} } }', []];
        yield 'built-in names are read in any case' => ['<?php class B { public INT $x { set(string $v) {} } }', [$error(36, 45)]];
        yield 'a qualified built-in name is reported once, as qualified' => ['<?php class B { public int $x { set(\string $v) {} } }', ["Type declaration 'string' must be unqualified @36-43"]];
    }

    /** @param list<string> $expected */
    #[DataProvider('setHookParameters')]
    #[Test]
    public function aSetHookParameterTakesWhatThePropertyHolds(string $source, array $expected): void
    {
        self::assertSame($expected, self::messages(self::parse($source, PhpVersion::Php84)->all()));
    }

    /** @return iterable<string, array{string}> */
    public static function classKinds(): iterable
    {
        yield 'class' => ['class'];
        yield 'readonly class' => ['readonly class'];
    }

    #[DataProvider('classKinds')]
    #[Test]
    public function aHookBodyIsCheckedAsAMethodBodyOfItsClass(string $kind): void
    {
        $closure = 'function (final public $p) {}';
        $inHook   = "<?php {$kind} C { public int \$x { get { \$f = {$closure}; return 1; } } }";
        $inMethod = "<?php {$kind} C { public function m() { \$f = {$closure}; } }";

        self::assertSame(
            self::messagesWithin($inMethod, $closure),
            self::messagesWithin($inHook, $closure),
        );
    }

    #[Test]
    public function partialApplicationIsCheckedForPhp86Only(): void
    {
        $source = '<?php function f(int $a): void {} $g = f(1, 2, ?);';

        self::assertSame(['Partial function application requires PHP 8.6 @39-49'], self::messages(self::parse($source, PhpVersion::Php85)->all()));
        self::assertSame(['Partial application of f(): too many arguments or placeholders @39-49'], self::messages(self::parse($source, PhpVersion::Php86)->all()));
    }

    #[Test]
    public function selfNamesTheClassOfItsNamespaceFromPhp85(): void
    {
        self::assertSame(['Duplicate type a\c is redundant @40-46'], self::messages(self::parse('<?php namespace A; class C { function f(self|C $x) {} }', PhpVersion::Php85)->all()));
    }

    #[Test]
    public function parentNamesAFullyQualifiedParentFromPhp85(): void
    {
        self::assertSame(['Duplicate type p is redundant @38-46'], self::messages(self::parse('<?php class C extends \P { function f(parent|P $x) {} }', PhpVersion::Php85)->all()));
    }

    #[Test]
    public function aFinallyBlockIsCheckedOnce(): void
    {
        self::assertSame(
            ['__PROPERTY__ outside a property hook evaluates to an empty string @23-35'],
            self::messages(self::parse('<?php try {} finally { __PROPERTY__; }', PhpVersion::Php84)->all()),
        );
    }

    #[Test]
    public function theNamesOfAnEmptyBracedNamespaceEndWithIt(): void
    {
        // Zend 8.4.28 stops at the duplicate type, before it verifies the
        // code after the namespace; Traversable is the global one.
        self::assertSame(
            ['Duplicate type Traversable is redundant @32-52'],
            self::messages(self::parse('<?php namespace N {} function f(iterable|Traversable $x) {}', PhpVersion::Php85)->all()),
        );
    }

    #[Test]
    public function aCancelledWalkChecksNoFurtherNode(): void
    {
        $ast   = self::tree('<?php $a; function f(public $p) {}');
        $bag   = new DiagnosticBag();
        $calls = 0;
        // The walk polls at its root, at the first statement, then at its variable.
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$calls): bool {
            return ++$calls === 3;
        }), $bag);

        try {
            (new PhpTypeChecker())->check(ast: $ast, symbols: new SymbolTable(), bag: $bag, budget: $budget);
            self::fail('the budget must stop the type checker');
        } catch (ResourceExhausted) {
        }

        self::assertSame([DiagnosticCode::RESOURCE_LIMIT_EXCEEDED], array_map(static fn(Diagnostic $d): int => $d->code, $bag->all()));
    }

    #[Test]
    public function theWalkPollsTheRootOfAnEmptyTree(): void
    {
        self::assertSame(1, self::polls('<?php '));
    }

    #[Test]
    public function underABudgetEveryPassRunsWhateverTheSourceHolds(): void
    {
        // A literal and a variable make trees of the same shape; without a
        // budget only the literal would leave the passes to run.
        self::assertSame(self::polls('<?php 1;'), self::polls('<?php $a;'));
        self::assertSame(self::polls('<?php f(1);'), self::polls('<?php f($a);'));
    }

    private static function parse(string $source, PhpVersion $version): DiagnosticBag
    {
        return (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source, new ParseConfig(targetVersion: $version))->diagnostics;
    }

    private static function tree(string $source): Node
    {
        $ast = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);

        return $ast;
    }

    /** The budget polls the type checker makes on $source. */
    private static function polls(string $source): int
    {
        $calls  = 0;
        $bag    = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$calls): bool {
            ++$calls;

            return false;
        }), $bag);
        (new PhpTypeChecker())->check(ast: self::tree($source), symbols: new SymbolTable(), bag: $bag, budget: $budget);

        return $calls;
    }

    /** @return list<string> the messages about $part of $source, at PHP 8.5 */
    private static function messagesWithin(string $source, string $part): array
    {
        $start = strpos($source, $part);
        self::assertIsInt($start);
        $inside = array_filter(
            self::parse($source, PhpVersion::Php85)->all(),
            static fn(Diagnostic $d): bool => $d->span->start->offset >= $start && $d->span->end->offset <= $start + \strlen($part),
        );

        return array_values(array_map(static fn(Diagnostic $d): string => $d->message, $inside));
    }

    /**
     * @param list<Diagnostic> $diagnostics
     * @return list<string>
     */
    private static function messages(array $diagnostics): array
    {
        return array_map(static fn(Diagnostic $d): string => "{$d->message} @{$d->span->start->offset}-{$d->span->end->offset}", $diagnostics);
    }
}
