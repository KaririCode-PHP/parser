<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\ArrayAccessNode;
use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationInterpolationContractsTest extends TestCase
{
    /** @return iterable<string, array{int, string}> */
    public static function unicodeCases(): iterable
    {
        yield 'ASCII' => [0x41, '41'];
        yield 'last ASCII' => [0x7F, '7f'];
        yield 'first two-byte' => [0x80, 'c280'];
        yield 'two-byte mixed bits' => [0x4B5, 'd2b5'];
        yield 'last two-byte' => [0x7FF, 'dfbf'];
        yield 'first three-byte' => [0x800, 'e0a080'];
        yield 'three-byte mixed bits' => [0x4E2D, 'e4b8ad'];
        yield 'last BMP' => [0xFFFF, 'efbfbf'];
        yield 'first four-byte' => [0x10000, 'f0908080'];
        yield 'emoji' => [0x1F642, 'f09f9982'];
        yield 'last codepoint' => [0x10FFFF, 'f48fbfbf'];
    }

    #[DataProvider('unicodeCases')]
    #[Test]
    public function unicodeEscapesDecodeToExactUtf8Bytes(int $point, string $hex): void
    {
        $node = self::interpolation('"\u{' . dechex($point) . '}$x";');
        self::assertCount(2, $node->parts());
        $literal = $node->parts()[0];
        self::assertInstanceOf(LiteralNode::class, $literal);
        self::assertSame($hex, bin2hex($literal->value()));
        self::assertInstanceOf(VariableNode::class, $node->parts()[1]);
    }

    #[Test]
    public function adjacentExpressionsDoNotCreateEmptyLiteralParts(): void
    {
        $node = self::interpolation('"$a$b";');
        self::assertCount(2, $node->parts());

        foreach ($node->parts() as $part) {
            self::assertInstanceOf(VariableNode::class, $part);
        }
    }

    #[Test]
    public function simpleOffsetsAndMemberNamesRetainExactSpans(): void
    {
        $source = '"$a[12] $b[$key] $obj->field $obj?->other";';
        $node = self::interpolation($source);
        $parts = $node->parts();
        self::assertCount(7, $parts);
        foreach ([0, 2] as $offset) {
            self::assertInstanceOf(ArrayAccessNode::class, $parts[$offset]);
            $index = $parts[$offset]->index();
            self::assertNotNull($index);
            self::assertSame($offset === 0 ? '12' : '$key', self::textAt(source: $source, start: $index->span()->start->offset, end: $index->span()->end->offset));
        }
        foreach ([4, 6] as $offset) {
            self::assertInstanceOf(PropertyAccessNode::class, $parts[$offset]);
            self::assertSame($offset === 6, $parts[$offset]->isNullSafe());
            self::assertSame($offset === 6 ? '$obj?->other' : '$obj->field', self::textAt(source: $source, start: $parts[$offset]->span()->start->offset, end: $parts[$offset]->span()->end->offset));
        }
    }

    #[Test]
    public function heredocIndentationAndCrLfAreDecodedWithoutTrailingNewline(): void
    {
        $source = "<<<TXT\r\n    first \$x\r\n    second\r\n    TXT;";
        $node = self::interpolation($source);
        self::assertCount(3, $node->parts());
        $first = $node->parts()[0];
        $last = $node->parts()[2];
        self::assertInstanceOf(LiteralNode::class, $first);
        self::assertInstanceOf(LiteralNode::class, $last);
        self::assertSame('first ', $first->value());
        self::assertSame("\r\nsecond", $last->value());
    }

    private static function textAt(string $source, int $start, int $end): string
    {
        return substr(string: '<?php ' . $source, offset: $start, length: $end - $start);
    }

    private static function interpolation(string $source): InterpolatedStringNode
    {
        $result = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($result->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $statement = $result->ast->statements()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);
        $node = $statement->expression();
        self::assertInstanceOf(InterpolatedStringNode::class, $node);

        return $node;
    }
}
