<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\ArgumentPlaceholderNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\PartialApplicationNode;
use KaririCode\Parser\Core\AST\Expr\VariadicPlaceholderNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class Php86PartialApplicationTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function validApplications(): array
    {
        return [
            'single' => ['f(1, ?)'],
            'two' => ['f(?, ?)'],
            'remaining' => ['f(1, ...)'],
            'mixed' => ['f(?, 2, ...)'],
            'named' => ['f(b: ?, a: 1)'],
            'named remaining' => ['f(b: 2, ...)'],
            'method' => ['$obj->f(1, ?)'],
            'static' => ['C::f(?, 2)'],
            'dynamic' => ['$fn(1, ?)'],
            'dynamic method' => ['$obj->{$method}(?)'],
        ];
    }

    #[DataProvider('validApplications')]
    #[Test]
    public function partialApplicationHasDistinctAstAndVersionGate(string $expression): void
    {
        $source = '<?php ' . $expression . ';';
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $modern = new ParseConfig(optimize: true, targetVersion: PhpVersion::Php86);
        $printer = new PrettyPrinter(strict: true);
        $result = $parser->parse($source, $modern);
        self::assertFalse($result->hasErrors(), $source);
        self::assertNotNull($result->ast);
        $stmt = $result->ast->children()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $stmt);
        self::assertInstanceOf(PartialApplicationNode::class, $stmt->expression());
        self::assertSame($expression, $printer->print($stmt->expression()));

        foreach ([PhpVersion::Php84, PhpVersion::Php85] as $version) {
            $legacy = $parser->parse($source, new ParseConfig(optimize: true, targetVersion: $version));
            self::assertContains(DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE, array_map(static fn($d): int => $d->code, $legacy->diagnostics->errors()));
        }

        $again = $parser->parse($printer->printFile($result->ast), $modern);
        self::assertFalse($again->hasErrors());
        self::assertNotNull($again->ast);
        self::assertSame($printer->printFile($result->ast), $printer->printFile($again->ast));
    }

    #[Test]
    public function singlePlaceholderAndRemainingPlaceholderAreDistinctFromFirstClassCallable(): void
    {
        $result = (new PhpParser())->parse('<?php f(?, ...); f(...);', new ParseConfig(targetVersion: PhpVersion::Php86));
        self::assertFalse($result->hasErrors());
        self::assertNotNull($result->ast);
        [$first, $second] = $result->ast->children();
        self::assertInstanceOf(ExpressionStmtNode::class, $first);
        self::assertInstanceOf(ExpressionStmtNode::class, $second);
        self::assertInstanceOf(PartialApplicationNode::class, $partial = $first->expression());
        self::assertInstanceOf(ArgumentPlaceholderNode::class, $partial->arguments()[0]);
        self::assertInstanceOf(VariadicPlaceholderNode::class, $partial->arguments()[1]);
        self::assertInstanceOf(FunctionCallNode::class, $second->expression());
    }

    /**
     * What Zend 8.6 reports compiling a call that creates a closure, or null:
     * zend_compile_args_ex() takes the arguments in order and reports the
     * first out of place, for each kind of argument after each kind seen;
     * zend_compile_method_call() then reports a nullsafe operator its
     * chain leaves open. The php-src 8.6.0 tests partial_application/
     * compile_errors_00[1-6] and first_class_callable_01[23] give the
     * messages; tests/Fixture/php86-lint-cases.php the verdicts.
     *
     * @return array<string, array{string, ?string}>
     */
    public static function closureCompileErrors(): array
    {
        $twice = 'Variadic placeholder may only appear once';
        $last = 'Variadic placeholder must be last';
        $named = 'Cannot use positional argument after named argument';
        $unpackingNamed = 'Cannot use argument unpacking after named arguments';
        $unpacking = 'Cannot combine partial application and unpacking';
        $nullsafe = 'Cannot combine nullsafe operator with Closure creation';

        return [
            'positional after positional' => ['f(?, 1);', null],
            'named after positional' => ['f(?, a: 1);', null],
            'rest after positional' => ['f(?, ...);', null],
            'unpacking after positional' => ['f(?, ...$a);', $unpacking],
            'positional after named' => ['f(a: ?, 1);', $named],
            'named after named' => ['f(a: ?, b: 1);', null],
            'rest after named' => ['f(a: ?, ...);', null],
            'unpacking after named' => ['f(a: ?, ...$a);', $unpackingNamed],
            'positional after rest' => ['f(..., 1);', $last],
            'named after rest' => ['f(..., a: 1);', $last],
            'rest after rest' => ['f(..., ...);', $twice],
            'unpacking after rest' => ['f(..., ...$a);', $unpacking],
            'positional after named and rest' => ['f(a: 1, ..., 1);', $named],
            'named after named and rest' => ['f(a: 1, ..., b: 1);', $last],
            'rest after named and rest' => ['f(a: 1, ..., ...);', $twice],
            'unpacking after named and rest' => ['f(a: 1, ..., ...$a);', $unpackingNamed],
            'the first argument out of place' => ['f(...$a, ..., ...);', $unpacking],
            'a placeholder after named arguments' => ['f(a: 1, b: 2, ?);', $named],
            'a repeated named placeholder throws when called' => ['f(a: ?, a: ?);', null],
            'a value for a named placeholder throws when called' => ['f(a: ?, a: 1);', null],
            'nullsafe partial method call' => ['$o?->f(1, ?);', $nullsafe],
            'nullsafe first-class callable' => ['$o?->f(...);', $nullsafe],
            'nullsafe property receiver' => ['$o?->p->f(?);', $nullsafe],
            'nullsafe call receiver' => ['$o?->p()->f(...);', $nullsafe],
            'nullsafe array receiver' => ['$o?->p[0]->f(?);', $nullsafe],
            'nullsafe static property receiver' => ['$o?->c::$p->f(...);', $nullsafe],
            'nullsafe static call receiver' => ['$o?->c::g()->f(?);', $nullsafe],
            'grouped nullsafe receiver' => ['($o?->p)->f(?);', $nullsafe],
            'layout before nullsafe' => ['$o?->f(..., ...);', $twice],
            'a class constant ends the chain' => ['$o?->c::C->f(...);', null],
            'a call result ends the chain' => ['$o?->f()(?);', null],
            'a grouped callee is a call' => ['($o?->f)(?);', null],
            'a static call checks no nullsafe operator' => ['$o?->c::f(?);', null],
            'an argument has its own chain' => ['f($o?->p, ?);', null],
            'a partial argument creates no closure of the call' => ['$o?->f(g(?));', null],
            'nullsafe on $this' => ['class C { function m() { $this?->f(?); } }', null],
            'nullsafe property of $this' => ['class C { function m() { $this?->p->f(...); } }', null],
            'a constant string naming this' => ["class C { function m() { \${'this'}?->f(...); \${\"th\\x69s\"}?->g(?); } }", null],
            'variable names are case-sensitive' => ['class C { function m() { $This?->f(...); } }', $nullsafe],
            'literals Zend joins as it parses' => ['class C { function m() { ${"th" . "is"}?->f(...); ${(\'t\' . "h") . ("i" . \'s\')}?->g(?); } }', null],
            'a join with a variable' => ['class C { function m($s) { ${"th" . $s}?->f(...); } }', $nullsafe],
            'a join past this' => ['class C { function m() { ${"this" . "x"}?->f(...); } }', $nullsafe],
            'a join short of this' => ['class C { function m() { ${"th" . "i"}?->f(...); } }', $nullsafe],
            'a number in a join' => ['class C { function m() { ${"this" . 1}?->f(...); } }', $nullsafe],
            'another operator' => ['class C { function m() { ${"th" + "is"}?->f(...); } }', $nullsafe],
            'a variable variable' => ['class C { function m($name) { ${$name}?->f(...); } }', $nullsafe],
            'a number names no $this' => ['class C { function m() { ${1}?->f(...); } }', $nullsafe],
            'new with a placeholder' => ['new C(1, ?);', 'Cannot create Closure for new expression'],
            'new with a rest placeholder first' => ['new C(..., 1);', 'Cannot create Closure for new expression'],
            'anonymous class with a placeholder' => ['new class(a: ?) {};', 'Cannot create Closure for new expression'],
            'attribute with a placeholder' => ['#[A(1, ?)] function f() {}', 'Cannot create Closure as attribute argument'],
            'a partial argument of new' => ['new C(f(?));', null],
        ];
    }

    #[DataProvider('closureCompileErrors')]
    #[Test]
    public function closureCompileErrorsAreZends(string $body, ?string $message): void
    {
        $result = (new PhpParser())->parse('<?php ' . $body, new ParseConfig(targetVersion: PhpVersion::Php86));
        $errors = $result->diagnostics->errors();

        self::assertSame($message, $errors === [] ? null : $errors[0]->message, $body);
        self::assertLessThanOrEqual(1, \count($errors), $body);
    }

    /** Zend does not compile the operand a constant left side decides (zend_compile_short_circuiting()). */
    #[Test]
    public function operandsZendDoesNotCompileReportNoClosureError(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $config = new ParseConfig(targetVersion: PhpVersion::Php86);
        foreach (['false && f(..., ...);', 'true || $o?->f(...);', 'false and $o?->f(?);', 'false && new C(?);'] as $body) {
            self::assertFalse($parser->parse('<?php ' . $body, $config)->hasErrors(), $body);
        }
        self::assertTrue($parser->parse('<?php true && f(..., ...);', $config)->hasErrors());
    }

    #[Test]
    public function trailingCommaAndGroupedReceiverContracts(): void
    {
        $parser = new PhpParser();
        $modern = new ParseConfig(targetVersion: PhpVersion::Php86);
        foreach (['f(1, ...,);', 'f(...,);', '($obj?->f)(?);'] as $body) {
            $source = '<?php ' . $body;
            self::assertFalse($parser->parse($source, $modern)->hasErrors(), $body);
            foreach ([PhpVersion::Php84, PhpVersion::Php85] as $version) {
                self::assertTrue($parser->parse($source, new ParseConfig(targetVersion: $version))->hasErrors(), $body);
            }
        }
        foreach (['($obj?->child)->f(?);', 'f(1, ..., ?);', 'f(a: ...);'] as $body) {
            self::assertTrue($parser->parse('<?php ' . $body, $modern)->hasErrors(), $body);
        }
    }

    #[Test]
    public function readonlyDefaultsAreVersionGatedWithoutRejectingPromotedDefaults(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        foreach (['class C { public readonly int $x = 1; }', 'readonly class C { public int $x = 1; }'] as $body) {
            foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $version) {
                $result = $parser->parse('<?php ' . $body, new ParseConfig(targetVersion: $version));
                self::assertSame($version !== PhpVersion::Php86, $result->hasErrors(), $body);
            }
        }

        self::assertFalse($parser->parse('<?php class C { public function __construct(public readonly int $x = 1) {} }')->hasErrors());
    }
}
