<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Expr\BinaryNode;
use KaririCode\Parser\Core\AST\Expr\UnaryNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationPrinterDispatchTest extends TestCase
{
    /** @return iterable<string, array{TokenKind, string}> */
    public static function binaryOperators(): iterable
    {
        yield 'addition' => [TokenKind::Plus, '+'];
        yield 'subtraction' => [TokenKind::Minus, '-'];
        yield 'multiplication' => [TokenKind::Asterisk, '*'];
        yield 'division' => [TokenKind::Slash, '/'];
        yield 'modulus' => [TokenKind::Percent, '%'];
        yield 'power' => [TokenKind::Power, '**'];
        yield 'concat' => [TokenKind::Concat, '.'];
        yield 'bit and' => [TokenKind::Ampersand, '&'];
        yield 'bit or' => [TokenKind::Pipe, '|'];
        yield 'bit xor' => [TokenKind::Caret, '^'];
        yield 'left shift' => [TokenKind::ShiftLeft, '<<'];
        yield 'right shift' => [TokenKind::ShiftRight, '>>'];
        yield 'boolean and' => [TokenKind::BoolAnd, '&&'];
        yield 'boolean or' => [TokenKind::BoolOr, '||'];
        yield 'equal' => [TokenKind::Equal, '=='];
        yield 'identical' => [TokenKind::Identical, '==='];
        yield 'not equal' => [TokenKind::NotEqual, '!='];
        yield 'not identical' => [TokenKind::NotIdentical, '!=='];
        yield 'less' => [TokenKind::Less, '<'];
        yield 'less equal' => [TokenKind::LessEqual, '<='];
        yield 'greater' => [TokenKind::Greater, '>'];
        yield 'greater equal' => [TokenKind::GreaterEqual, '>='];
        yield 'spaceship' => [TokenKind::Spaceship, '<=>'];
        yield 'keyword and' => [TokenKind::KwAnd, 'and'];
        yield 'keyword or' => [TokenKind::KwOr, 'or'];
        yield 'keyword xor' => [TokenKind::KwXor, 'xor'];
        yield 'coalesce' => [TokenKind::Coalesce, '??'];
    }

    #[DataProvider('binaryOperators')]
    #[Test]
    public function binaryPrinterRetainsExactOperator(TokenKind $kind, string $operator): void
    {
        $span = Span::zero();
        $node = new BinaryNode($kind, new VariableNode('$a', $span), new VariableNode('$b', $span), $span);
        self::assertSame('($a ' . $operator . ' $b)', (new PrettyPrinter(strict: true))->print($node));
    }

    /** @return iterable<string, array{TokenKind, string}> */
    public static function unaryOperators(): iterable
    {
        yield 'not' => [TokenKind::BoolNot, '!'];
        yield 'complement' => [TokenKind::Tilde, '~'];
        yield 'silence' => [TokenKind::At, '@'];
        yield 'reference' => [TokenKind::Ampersand, '&'];
        yield 'increment' => [TokenKind::Increment, '++'];
        yield 'decrement' => [TokenKind::Decrement, '--'];
        yield 'clone' => [TokenKind::KwClone, 'clone '];
        yield 'throw' => [TokenKind::KwThrow, 'throw '];
    }

    #[DataProvider('unaryOperators')]
    #[Test]
    public function unaryPrinterRetainsExactPrefix(TokenKind $kind, string $operator): void
    {
        $span = Span::zero();
        $node = new UnaryNode(operator: $kind, operand: new VariableNode('$a', $span), prefix: true, nodeSpan: $span);
        self::assertSame($operator . '$a', (new PrettyPrinter(strict: true))->print($node));
    }

    #[Test]
    public function unionAndIntersectionPrinterPreserveEveryPart(): void
    {
        $span = Span::zero();
        $int = new TypeNode(name: 'int', isNullable: false, isUnion: false, isIntersection: false, parts: [], nodeSpan: $span);
        $string = new TypeNode(name: 'string', isNullable: false, isUnion: false, isIntersection: false, parts: [], nodeSpan: $span);
        $a = new TypeNode(name: 'A', isNullable: false, isUnion: false, isIntersection: false, parts: [], nodeSpan: $span);
        $b = new TypeNode(name: 'B', isNullable: false, isUnion: false, isIntersection: false, parts: [], nodeSpan: $span);
        $union = new TypeNode(name: '', isNullable: false, isUnion: true, isIntersection: false, parts: [$int, $string], nodeSpan: $span);
        $intersection = new TypeNode(name: '', isNullable: false, isUnion: false, isIntersection: true, parts: [$a, $b], nodeSpan: $span);
        $printer = new PrettyPrinter(strict: true);
        self::assertSame('int|string', $printer->print($union));
        self::assertSame('A&B', $printer->print($intersection));
    }

    /** @return iterable<string, array{string, string}> */
    public static function statements(): iterable
    {
        yield 'compound assignment' => ['$a **= 2;', '**='];
        yield 'coalesce assignment' => ['$a ??= 2;', '??='];
        yield 'shift assignment' => ['$a <<= 2;', '<<='];
        yield 'bit assignment' => ['$a ^= 2;', '^='];
        yield 'include once' => ['include_once $file;', 'include_once'];
        yield 'require once' => ['require_once $file;', 'require_once'];
        yield 'match' => ['$a = match ($b) { 1, 2 => true, default => false };', 'default => false'];
        yield 'union signature' => ['function f(int|string $x): int|string { return $x; }', 'int|string'];
        yield 'intersection signature' => ['function f(A&B $x): A&B { return $x; }', 'A&B'];
    }

    #[DataProvider('statements')]
    #[Test]
    public function statementPrinterIsStableAndRetainsSyntax(string $source, string $required): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false);
        $parsed = $parser->parse('<?php ' . $source, $config);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $printer = new PrettyPrinter(strict: true);
        $output = $printer->printFile($parsed->ast);
        self::assertStringContainsString($required, $output);
        $again = $parser->parse($output, $config);
        self::assertFalse($again->hasErrors(), $output);
        self::assertInstanceOf(BlockNode::class, $again->ast);
        self::assertSame($output, $printer->printFile($again->ast));
    }
}
