<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\ErrorNode;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Exception\ConfigurationException;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationParserPrinterTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function programs(): iterable
    {
        yield 'multiple match conditions' => ['match ($x) { 1, 2 => 3, default => 4 };'];
        yield 'dynamic names' => ['$o->{$method}(1, 2); C::{$method}(1, 2);'];
        yield 'multiple anonymous interfaces' => ['$o = new class implements A, B { public function f() {} };'];
        yield 'array destructuring' => ['list(, $x, , $y) = $a;'];
        yield 'named arguments' => ['f(a: 1, b: 2);'];
        yield 'spread and callable' => ['f(...$args); $f = f(...);'];
        yield 'nested unary and binary' => ['($a + $b) * -$c ** 2;'];
        yield 'switch' => ['switch ($x) { case 1: echo 1; break; default: echo 2; echo 3; }'];
        yield 'closure' => ['$f = function (int $x) use ($y): int { return $x + $y; };'];
        yield 'namespace' => ['namespace A { use B\C as D; function run() { return new D(); } }'];
    }

    #[DataProvider('programs')]
    #[Test]
    public function strictPrinterIsIdempotentOnSupportedConstructs(string $source): void
    {
        $printer = new PrettyPrinter(strict: true);
        $original = self::block('<?php ' . $source);
        $printed = $printer->printFile($original);
        $reparsed = self::block($printed);
        self::assertSame($printed, $printer->printFile($reparsed));
        self::assertCount(count($original->statements()), $reparsed->statements());
    }

    #[Test]
    public function prattPreservesExplicitGroupingAndPowerAssociativity(): void
    {
        $block = self::block('<?php ($a + $b) * $c; $a ** $b ** $c;');
        $first = $block->statements()[0]->children()[0];
        $second = $block->statements()[1]->children()[0];
        self::assertInstanceOf(Expr\BinaryNode::class, $first);
        self::assertSame(TokenKind::Asterisk, $first->operator());
        self::assertInstanceOf(Expr\BinaryNode::class, $first->left());
        self::assertSame(TokenKind::Plus, $first->left()->operator());
        self::assertTrue($first->left()->attribute('parenthesized'));
        self::assertInstanceOf(Expr\BinaryNode::class, $second);
        self::assertSame(TokenKind::Power, $second->operator());
        self::assertInstanceOf(Expr\BinaryNode::class, $second->right());
        self::assertSame(TokenKind::Power, $second->right()->operator());
    }

    #[Test]
    public function strictPrinterRejectsErrorNodeWithUsefulMessage(): void
    {
        $node = new ErrorNode(nodeSpan: Span::zero(), message: 'invalid expression', code: DiagnosticCode::UNEXPECTED_TOKEN);
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('PrettyPrinter cannot safely print node');
        (new PrettyPrinter(strict: true))->printFile($node);
    }

    #[Test]
    public function printerCanBeReusedAfterStrictFailure(): void
    {
        $printer = new PrettyPrinter(strict: true);
        $valid = self::block('<?php function f() { if (true) { return 1; } }');
        $expected = $printer->printFile($valid);
        try {
            $printer->printFile(new BlockNode([new ErrorNode(nodeSpan: Span::zero(), message: 'invalid', code: DiagnosticCode::UNEXPECTED_TOKEN)], Span::zero()));
            self::fail('Strict printing must reject an error node');
        } catch (ConfigurationException) {
            self::assertSame($expected, $printer->printFile($valid));
        }
    }

    private static function block(string $source): BlockNode
    {
        $parsed = (new PhpParser())->parse($source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);

        return $parsed->ast;
    }
}
