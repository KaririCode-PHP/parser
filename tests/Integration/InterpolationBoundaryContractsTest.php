<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\ArrayAccessNode;
use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\InterpolationKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Core\Parser\Pratt\StringInterpolation;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InterpolationBoundaryContractsTest extends TestCase
{
    /** @return iterable<string, array{string, TokenKind, string}> */
    public static function numericKeys(): iterable
    {
        yield 'zero' => ['0', TokenKind::LiteralInteger, '0'];
        yield 'negative integer' => ['-1', TokenKind::LiteralInteger, '-1'];
        yield 'positive integer' => ['12', TokenKind::LiteralInteger, '12'];
        yield 'leading zero' => ['01', TokenKind::LiteralString, "'01'"];
        yield 'negative leading zero' => ['-01', TokenKind::LiteralString, "'-01'"];
        yield 'negative zero' => ['-0', TokenKind::LiteralString, "'-0'"];
        yield 'hex' => ['0x1', TokenKind::LiteralString, "'0x1'"];
        yield 'hex separator' => ['0Xf_f', TokenKind::LiteralString, "'0Xf_f'"];
        yield 'binary' => ['0b1', TokenKind::LiteralString, "'0b1'"];
        yield 'negative binary' => ['-0B11', TokenKind::LiteralString, "'-0B11'"];
        yield 'explicit octal' => ['0o77', TokenKind::LiteralString, "'0o77'"];
        yield 'decimal separator' => ['1_0', TokenKind::LiteralString, "'1_0'"];
        yield 'negative separator' => ['-1_0', TokenKind::LiteralString, "'-1_0'"];
        yield 'largest integer' => [(string) PHP_INT_MAX, TokenKind::LiteralInteger, (string) PHP_INT_MAX];
        $overflow = (string) PHP_INT_MAX . '0';
        yield 'overflow' => [$overflow, TokenKind::LiteralString, "'{$overflow}'"];
    }

    #[DataProvider('numericKeys')]
    #[Test]
    public function simpleNumericStringKeysUseNativeArrayKeySpelling(string $raw, TokenKind $kind, string $expected): void
    {
        $source = '"$a[' . $raw . ']"';
        self::assertNotEmpty(token_get_all('<?php ' . $source . ';', TOKEN_PARSE));
        $node = self::interpolation($source);
        self::assertCount(1, $node->parts());
        self::assertInstanceOf(ArrayAccessNode::class, $access = $node->parts()[0]);
        self::assertInstanceOf(VariableNode::class, $access->array());
        self::assertSame('$a', $access->array()->name());
        self::assertInstanceOf(LiteralNode::class, $index = $access->index());
        self::assertSame($kind, $index->literalKind());
        self::assertSame($expected, $index->value());
        self::assertSame(104, $index->span()->start->offset);
        self::assertSame(104 + strlen($raw), $index->span()->end->offset);
        self::assertSame(101, $access->span()->start->offset);
        self::assertSame(105 + strlen($raw), $access->span()->end->offset);
    }

    #[Test]
    public function nativeNumericStringOffsetsDoNotEvaluateAsNumericExpressions(): void
    {
        $a = [1 => 'integer', '01' => 'leading', '0x1' => 'hex', '0b1' => 'binary', '0o1' => 'octal', '-0' => 'negative zero', '1_0' => 'separator', 10 => 'ten'];
        self::assertSame(
            ['integer', 'leading', 'hex', 'binary', 'octal', 'negative zero', 'separator'],
            self::nativeOffsets($a),
        );
    }

    /**
     * @param array<int|string, string> $a
     * @return list<string>
     */
    private static function nativeOffsets(array $a): array
    {
        return ["$a[1]", "$a[01]", "$a[0x1]", "$a[0b1]", "$a[0o1]", "$a[-0]", "$a[1_0]"];
    }

    #[Test]
    public function decodedBytesAcrossAllUtf8WidthsAndEscapeFamilies(): void
    {
        $raw = <<<'TEXT'
"\n\r\t\v\e\f\101\x42\u{7f}\u{80}\u{7ff}\u{800}\u{ffff}\u{10000}\u{10ffff}\$\\\"\q{$x}"
TEXT;
        $node = self::interpolation($raw);
        self::assertCount(2, $node->parts());
        self::assertInstanceOf(LiteralNode::class, $literal = $node->parts()[0]);
        self::assertSame("\n\r\t\v\e\fAB\u{7f}\u{80}\u{7ff}\u{800}\u{ffff}\u{10000}\u{10ffff}" . '$\"' . '\q', $literal->value());
        self::assertInstanceOf(VariableNode::class, $variable = $node->parts()[1]);
        self::assertSame('$x', $variable->name());
    }

    #[Test]
    public function simplePropertyAndNullsafePropertySpansUseByteOffsets(): void
    {
        $raw = '"é $o->prop $o?->name"';
        $node = self::interpolation($raw);
        self::assertCount(4, $node->parts());
        self::assertInstanceOf(PropertyAccessNode::class, $first = $node->parts()[1]);
        self::assertInstanceOf(PropertyAccessNode::class, $last = $node->parts()[3]);
        self::assertSame('prop', $first->property());
        self::assertFalse($first->isNullSafe());
        self::assertSame('name', $last->property());
        self::assertTrue($last->isNullSafe());
        self::assertSame([104, 112], [$first->span()->start->offset, $first->span()->end->offset]);
        self::assertSame([113, 122], [$last->span()->start->offset, $last->span()->end->offset]);
        self::assertSame([11, 19], [$first->span()->start->column, $first->span()->end->column]);
    }

    #[Test]
    public function heredocCrLfAndIndentationKeepAbsoluteSpans(): void
    {
        $raw = "<<<EOT\r\n    " . '{$x}' . "  tail\r\n      " . '$y' . "\r\n    EOT";
        $node = self::interpolation($raw);
        self::assertSame(InterpolationKind::Heredoc, $node->interpolationKind());
        self::assertCount(3, $node->parts());
        self::assertInstanceOf(VariableNode::class, $first = $node->parts()[0]);
        self::assertInstanceOf(LiteralNode::class, $literal = $node->parts()[1]);
        self::assertInstanceOf(VariableNode::class, $last = $node->parts()[2]);
        self::assertSame("  tail\r\n  ", $literal->value());
        self::assertSame([5, 5, 113], [$first->span()->start->line, $first->span()->start->column, $first->span()->start->offset]);
        self::assertSame([6, 6], [$last->span()->start->line, $last->span()->start->column]);
        self::assertSame('$y', $last->name());
    }

    #[Test]
    public function dollarBraceVariableAndNestedOffsetsPreserveStructure(): void
    {
        $node = self::interpolation('"${name} ${name[$k]} ${$dyn}"');
        self::assertCount(5, $node->parts());
        self::assertInstanceOf(VariableNode::class, $first = $node->parts()[0]);
        self::assertSame('$name', $first->name());
        self::assertInstanceOf(ArrayAccessNode::class, $access = $node->parts()[2]);
        self::assertInstanceOf(VariableNode::class, $access->array());
        self::assertSame('$name', $access->array()->name());
        self::assertInstanceOf(VariableNode::class, $index = $access->index());
        self::assertSame('$k', $index->name());
        self::assertInstanceOf(VariableNode::class, $dynamic = $node->parts()[4]);
        self::assertInstanceOf(VariableNode::class, $inner = $dynamic->nameExpression());
        self::assertSame('$dyn', $inner->name());
    }

    #[Test]
    public function emptyShellAndNonInterpolatingLayouts(): void
    {
        $splitter = new StringInterpolation(new ExpressionParser());
        $empty = $splitter->parse(self::token('``'), null);
        self::assertNotNull($empty);
        self::assertSame(InterpolationKind::ShellExec, $empty->interpolationKind());
        self::assertSame([], $empty->parts());
        foreach (["''", '""', "'\$x'", '"plain \$x"', "<<<'EOT'\n" . '$x' . "\nEOT", "<<<EOT\nEOT"] as $raw) {
            self::assertNull($splitter->parse(self::token($raw), null));
        }
    }

    #[Test]
    public function malformedEmptyDollarBraceReportsDiagnosticWithoutRequiringBag(): void
    {
        $splitter = new StringInterpolation(new ExpressionParser());
        $token = self::token('"${}"');
        $bag = new DiagnosticBag();
        self::assertNull($splitter->parse($token, $bag));
        self::assertNotEmpty($bag->errors());
        self::assertNull($splitter->parse($token, null));
    }

    private static function interpolation(string $source): InterpolatedStringNode
    {
        $bag = new DiagnosticBag();
        $node = (new StringInterpolation(new ExpressionParser()))->parse(self::token($source), $bag);
        self::assertSame([], $bag->errors());
        self::assertNotNull($node);

        return $node;
    }

    private static function token(string $source): Token
    {
        return new Token(TokenKind::LiteralEncapsedString, $source, new Span(new Position(4, 7, 100), new Position(4, 7 + strlen($source), 100 + strlen($source))));
    }
}
