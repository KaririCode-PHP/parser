<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\ErrorNode;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Exception\ConfigurationException;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationParserPrinterContractsTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function unicodeCases(): iterable
    {
        yield 'ASCII upper' => ['7F', "\u{7F}"];
        yield 'two bytes lower' => ['80', "\u{80}"];
        yield 'two bytes mixed' => ['3A9', 'Ω'];
        yield 'two bytes upper' => ['7FF', "\u{7FF}"];
        yield 'three bytes lower' => ['800', "\u{800}"];
        yield 'three bytes mixed' => ['4E2D', '中'];
        yield 'three bytes upper' => ['FFFF', "\u{FFFF}"];
        yield 'four bytes lower' => ['10000', "\u{10000}"];
        yield 'four bytes mixed' => ['1F600', '😀'];
        yield 'four bytes upper' => ['10FFFF', "\u{10FFFF}"];
    }

    #[DataProvider('unicodeCases')]
    #[Test]
    public function unicodeInterpolationDecodesEveryUtf8Width(string $hex, string $expected): void
    {
        $literal = '"\u{' . $hex . '}$x"';
        $value = self::expression($literal);
        self::assertInstanceOf(Expr\InterpolatedStringNode::class, $value);
        $parts = $value->parts();
        self::assertCount(2, $parts);
        self::assertInstanceOf(Expr\LiteralNode::class, $parts[0]);
        self::assertSame($expected, $parts[0]->value());
        self::assertInstanceOf(Expr\VariableNode::class, $parts[1]);
        self::assertSame('$x', $parts[1]->name());
    }

    #[Test]
    public function multipleDeclarationsPreserveEveryMemberAndModifier(): void
    {
        $block = self::block('class A { private const int X = 1, Y = 2; protected int $x = 1, $y = 2; public protected(set) int $z; }');
        $class = $block->statements()[0];
        self::assertInstanceOf(Decl\ClassNode::class, $class);
        $members = $class->members();
        self::assertCount(5, $members);

        foreach (['X', 'Y'] as $i => $name) {
            $constant = $members[$i];
            self::assertInstanceOf(Decl\ClassConstantNode::class, $constant);
            self::assertSame($name, $constant->name());
            self::assertSame(Visibility::Private, $constant->visibility());
        }

        foreach (['x', 'y'] as $i => $name) {
            $property = $members[$i + 2];
            self::assertInstanceOf(Decl\PropertyNode::class, $property);
            self::assertSame($name, $property->name());
            self::assertSame(Visibility::Protected, $property->visibility());
        }

        $property = $members[4];
        self::assertInstanceOf(Decl\PropertyNode::class, $property);
        self::assertSame(Visibility::Protected, $property->writeVisibility());
    }

    #[Test]
    public function variableVariablesRetainStaticAndDynamicNames(): void
    {
        $simple = self::expression('$$name');
        self::assertInstanceOf(Expr\VariableNode::class, $simple);
        self::assertSame('$$name', $simple->name());
        $dynamic = self::expression('${f()}');
        self::assertInstanceOf(Expr\VariableNode::class, $dynamic);
        self::assertInstanceOf(Expr\FunctionCallNode::class, $dynamic->nameExpression());
    }

    /** @return iterable<string, array{string, string}> */
    public static function printerCases(): iterable
    {
        yield 'aliased import' => ['use Vendor\Package as P;', 'use Vendor\Package as P;'];
        yield 'function import' => ['use function Vendor\helper as h;', 'use function Vendor\helper as h;'];
        yield 'constant import' => ['use const Vendor\VALUE as V;', 'use const Vendor\VALUE as V;'];
        yield 'attributed function reference' => ['#[A] function &f() { return $x; }', 'function &f('];
        yield 'attributed interface' => ['#[A] interface I {}', "#[A]\ninterface I"];
        yield 'attributed trait' => ['#[A] trait T {}', "#[A]\ntrait T"];
        yield 'attributed enum' => ['#[A] enum E: int { #[B] case X = 1; }', "#[A]\nenum E: int"];
        yield 'readonly class' => ['readonly class A {}', 'readonly class A'];
        yield 'continue level' => ['while (true) { while (true) { continue 2; } }', 'continue 2;'];
        yield 'single statement body' => ['if ($x) echo 1;', 'echo 1;'];
        yield 'empty statement' => [';', ";\n"];
        yield 'nullable signature' => ['function f(?int $x): ?int { return $x; }', 'function f(?int $x): ?int'];
    }

    #[DataProvider('printerCases')]
    #[Test]
    public function printerPreservesSemanticSyntaxAndIsStable(string $source, string $fragment): void
    {
        $printer = new PrettyPrinter(strict: true);
        $printed = $printer->printFile(self::block($source));
        self::assertStringContainsString($fragment, $printed);
        self::assertSame($printed, $printer->printFile(self::block(substr($printed, 5))));
    }

    #[Test]
    public function singleExpressionFileAndStrictFailure(): void
    {
        $printer = new PrettyPrinter();
        $node = new Expr\VariableNode('$x', Span::zero());
        self::assertSame("<?php\n\n\$x;\n", $printer->printFile($node));
        $error = new ErrorNode(nodeSpan: Span::zero(), message: 'invalid', code: DiagnosticCode::UNEXPECTED_TOKEN);
        self::assertSame('/* error */', $printer->print($error));
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('PrettyPrinter cannot safely print node');
        (new PrettyPrinter(strict: true))->print($error);
    }

    private static function expression(string $source): \KaririCode\Parser\Core\AST\Node
    {
        $statement = self::block($source . ';')->statements()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);

        return $statement->expression();
    }

    private static function block(string $source): BlockNode
    {
        $result = (new PhpParser())->parse('<?php ' . $source, new ParseConfig(bind: false, typeCheck: false));
        self::assertSame([], $result->diagnostics->errors(), $source);
        self::assertInstanceOf(BlockNode::class, $result->ast);

        return $result->ast;
    }
}
