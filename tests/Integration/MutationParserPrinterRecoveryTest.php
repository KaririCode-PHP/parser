<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\ClassConstantNode;
use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationParserPrinterRecoveryTest extends TestCase
{
    #[Test]
    public function defaultDiagnosticCapsKeepSeparateErrorAndWarningBudgets(): void
    {
        $bag = new DiagnosticBag();
        $span = Span::zero();
        for ($i = 0; $i < 801; ++$i) {
            $bag->warning(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'warning', span: $span);
        }
        for ($i = 0; $i < 201; ++$i) {
            $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'error', span: $span);
        }
        self::assertCount(200, $bag->errors());
        self::assertCount(1000, $bag->all());
        self::assertTrue($bag->isTruncated());
    }

    #[Test]
    public function recoveryCascadeExpiresAfterExactlyTenConsumedTokens(): void
    {
        $bag = new DiagnosticBag();
        $cursor = (new PhpLexer())->stream('<?php ; $a = 1; $b = 2; $c = 3;', $bag);
        $cursor->match(TokenKind::OpenTag);
        $recovery = new ErrorRecovery(0);
        $recovery->recover(cursor: $cursor, bag: $bag, code: DiagnosticCode::UNEXPECTED_TOKEN);
        $span = Span::zero();

        // Panic recovery consumed the initial semicolon.
        for ($i = 0; $i < 9; ++$i) {
            $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'cascade', span: $span);
            self::assertSame(Severity::Info, $bag->all()[count($bag->all()) - 1]->severity);
            $cursor->consume();
        }
        $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'primary', span: $span);
        self::assertSame(Severity::Error, $bag->all()[count($bag->all()) - 1]->severity);
        self::assertSame(0, $recovery->remainingBudget());
    }

    #[Test]
    public function parserPreservesEveryCommaSeparatedMember(): void
    {
        $block = self::block('class A { public int $x = 1, $y = 2, $z = 3; public const int X = 1, Y = 2, Z = 3; }');
        $class = $block->statements()[0];
        self::assertInstanceOf(ClassNode::class, $class);
        $names = [];

        foreach ($class->members() as $member) {
            self::assertTrue($member instanceof PropertyNode || $member instanceof ClassConstantNode);
            $names[] = $member->name();
        }

        self::assertSame(['x', 'y', 'z', 'X', 'Y', 'Z'], $names);
    }

    #[Test]
    public function variableVariableNameKeepsEveryDollar(): void
    {
        $block = self::block('$$x; $$$x;');
        foreach ($block->statements() as $index => $statement) {
            $node = $statement->children()[0];
            self::assertInstanceOf(VariableNode::class, $node);
            self::assertSame(str_repeat('$', $index + 2) . 'x', $node->name());
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function printCases(): iterable
    {
        yield 'attributes and reference function' => ['#[A] function &f() { return $x; }', ['#[A]', 'function &f(']];
        yield 'attribute interface' => ['#[A] interface I extends J, K {}', ['#[A]', 'interface I extends J, K']];
        yield 'attribute trait' => ['#[A] trait T {}', ['#[A]', 'trait T']];
        yield 'attribute enum' => ['#[A] enum E: int { #[B] case X = 1; }', ['#[A]', '#[B]', 'enum E: int', 'case X = 1;']];
        yield 'readonly class' => ['readonly class A {}', ['readonly class A']];
        yield 'grouped function imports' => ['use function A\{f, g};', ['function f', 'function g']];
        yield 'grouped constant imports' => ['use const A\{X, Y};', ['const X', 'const Y']];
        yield 'single statement body' => ['if ($x) echo 1;', ['echo 1;']];
        yield 'property hook' => ['class A { public int $x { &get => $this->x; } }', ['&get']];
    }

    /** @param list<string> $required */
    #[DataProvider('printCases')]
    #[Test]
    public function printerPreservesDeclarationSemanticsAcrossRoundTrip(string $source, array $required): void
    {
        $printer = new PrettyPrinter(strict: true);
        $printed = $printer->printFile(self::block($source));
        foreach ($required as $fragment) {
            self::assertStringContainsString($fragment, $printed);
        }
        $parsed = (new PhpParser())->parse($printed);
        self::assertFalse($parsed->hasErrors(), $printed);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        self::assertSame($printed, $printer->printFile($parsed->ast));
    }

    private static function block(string $source): BlockNode
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);

        return $parsed->ast;
    }
}
