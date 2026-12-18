<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Lexer\NativeTokenStream;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A parsed span holds two offsets and builds each position on its first
 * read (ADR-020); a span built from positions holds them. Both read,
 * serialize, print and compare by equals() the same; `==` tells them apart.
 */
final class SpanTest extends TestCase
{
    private const string SOURCE = "<?php\nfunction f(\$a) {\n    return \$a + 1;\n}\n";

    #[Test]
    public function aParsedSpanBuildsEachPositionOnceOnRead(): void
    {
        $span = self::cursor(self::SOURCE)->spanOf(4);

        self::assertSame([17, 19], [$span->startOffset, $span->endOffset]);
        self::assertSame([2, 11, 17], [$span->start->line, $span->start->column, $span->start->offset]);
        self::assertSame([2, 13, 19], [$span->end->line, $span->end->column, $span->end->offset]);
        self::assertSame($span->start, $span->start, 'kept for the next read');
    }

    #[Test]
    public function everyNodeSpanReadsAsTheSourceCountsIt(): void
    {
        $result = (new PhpParser())->parse(self::SOURCE);
        $seen   = 0;
        $walk   = static function (mixed $node) use (&$walk, &$seen): void {
            if (!$node instanceof \KaririCode\Parser\Core\AST\Node) {
                return;
            }

            $span = $node->span();

            foreach ([$span->start, $span->end] as $position) {
                $before = \substr(self::SOURCE, 0, $position->offset);
                $line   = \strrpos($before, "\n");
                self::assertSame([1 + \substr_count($before, "\n"), $line === false ? $position->offset : $position->offset - $line - 1], [$position->line, $position->column]);
            }

            self::assertSame([$span->start->offset, $span->end->offset], [$span->startOffset, $span->endOffset]);
            ++$seen;

            foreach ($node->children() as $child) {
                $walk($child);
            }
        };

        $walk($result->ast);
        self::assertGreaterThan(5, $seen);
    }

    #[Test]
    public function equalsAcrossTheTwoKindsAndEqualityOperatorDoesNot(): void
    {
        $parsed = self::cursor(self::SOURCE)->spanOf(4);
        $built  = new Span(new Position(line: 2, column: 11, offset: 17), new Position(line: 2, column: 13, offset: 19));

        self::assertTrue($parsed->equals($built));
        self::assertTrue($built->equals($parsed));
        self::assertNotEquals($built, $parsed, 'a parsed span keeps its source lines');
        self::assertFalse($parsed->equals(new Span(new Position(line: 2, column: 11, offset: 17), new Position(line: 2, column: 14, offset: 20))));
        self::assertFalse($parsed->equals(new Span(new Position(line: 3, column: 11, offset: 17), new Position(line: 3, column: 13, offset: 19))), 'same offsets, other lines');
    }

    #[Test]
    public function equalsChecksOffsetsLinesAndColumnsEachOnItsOwn(): void
    {
        $span = new Span(new Position(line: 1, column: 0, offset: 10), new Position(line: 1, column: 5, offset: 15));

        // Positions alike, one offset not: offsets alone decide.
        self::assertFalse($span->equals(new Span(new Position(line: 1, column: 0, offset: 10), new Position(line: 1, column: 5, offset: 17))));
        self::assertFalse($span->equals(new Span(new Position(line: 1, column: 0, offset: 12), new Position(line: 1, column: 5, offset: 15))));

        // Offsets alike, one coordinate not.
        self::assertFalse($span->equals(new Span(new Position(line: 1, column: 3, offset: 10), new Position(line: 1, column: 5, offset: 15))), 'start column');
        self::assertFalse($span->equals(new Span(new Position(line: 2, column: 0, offset: 10), new Position(line: 1, column: 5, offset: 15))), 'start line');
        self::assertFalse($span->equals(new Span(new Position(line: 1, column: 0, offset: 10), new Position(line: 1, column: 6, offset: 15))), 'end column');
        self::assertFalse($span->equals(new Span(new Position(line: 3, column: 5, offset: 10), new Position(line: 3, column: 5, offset: 15))), 'lines');
        self::assertTrue($span->equals(new Span(new Position(line: 1, column: 0, offset: 10), new Position(line: 1, column: 5, offset: 15))));
    }

    #[Test]
    public function debugInfoShowsTheTwoPositions(): void
    {
        $span = self::cursor(self::SOURCE)->spanOf(4);

        self::assertSame(['start' => $span->start, 'end' => $span->end], $span->__debugInfo());
    }

    #[Test]
    public function mergeAfterAReadBuildsTheMergedPositions(): void
    {
        $cursor = self::cursor(self::SOURCE);
        $param  = $cursor->spanOf(4);
        $body   = $cursor->spanOf(7);

        // The operand's positions are built: the merged span must not reuse them.
        self::assertSame([2, 11], [$param->start->line, $param->start->column]);
        self::assertSame([2, 13], [$param->end->line, $param->end->column]);

        $merged = Span::merge($param, $body);

        self::assertSame([17, 33], [$merged->startOffset, $merged->endOffset]);
        self::assertSame([2, 11, 3, 10], [$merged->start->line, $merged->start->column, $merged->end->line, $merged->end->column]);
    }

    #[Test]
    public function serializesAsTheSpanItsPositionsBuild(): void
    {
        $parsed = self::cursor(self::SOURCE)->spanOf(4);
        $built  = new Span(new Position(line: 2, column: 11, offset: 17), new Position(line: 2, column: 13, offset: 19));

        self::assertSame(\serialize($built), \serialize($parsed));

        $back = \unserialize(\serialize($parsed));
        self::assertInstanceOf(Span::class, $back);
        self::assertTrue($back->equals($parsed));
        self::assertSame([17, 19], [$back->startOffset, $back->endOffset]);
        self::assertSame(\print_r($built, true), \print_r($parsed, true));
    }

    #[Test]
    public function mergeOfOneParsesSpansKeepsACoveringOperand(): void
    {
        $cursor = self::cursor(self::SOURCE);
        $name   = $cursor->spanOf(2);
        $node   = $cursor->join(1, 4);

        self::assertSame($node, Span::merge($node, $name));
        self::assertSame($node, Span::merge($name, $node));

        $merged = Span::merge($cursor->spanOf(1), $cursor->spanOf(4));
        self::assertTrue($merged->equals($node));
        self::assertSame([2, 0, 2, 13], [$merged->start->line, $merged->start->column, $merged->end->line, $merged->end->column]);
    }

    #[Test]
    public function mergeAcrossKindsBuildsFromPositions(): void
    {
        $parsed = self::cursor(self::SOURCE)->spanOf(4);
        $after  = new Span(new Position(line: 3, column: 4, offset: 27), new Position(line: 3, column: 10, offset: 33));
        $merged = Span::merge($parsed, $after);

        self::assertSame([2, 11, 3, 10], [$merged->start->line, $merged->start->column, $merged->end->line, $merged->end->column]);
        self::assertSame($after->end, $merged->end);
    }

    #[Test]
    public function nothingOutsideTheSpanWritesIt(): void
    {
        $public = [];

        foreach ((new \ReflectionClass(Span::class))->getProperties() as $property) {
            if ($property->isPublic()) {
                $public[] = $property->getName();
                self::assertTrue($property->isPrivateSet(), $property->getName());
            }
        }

        self::assertSame(['startOffset', 'endOffset', 'start', 'end'], $public);
    }

    #[Test]
    public function packedMergePreservesFullWidthCoordinatesAndFallsBackOnOverflow(): void
    {
        if (\PHP_INT_SIZE < 8) {
            self::markTestSkipped('Packed spans require a 64-bit integer.');
        }

        $blank = Span::blankPacked();
        $leftPacked = Span::pack(0x1FFFFF, 0x3FFF, 0x1FFFFF, 0x3FFF);
        self::assertNotNull($leftPacked);
        $left = $blank->overPacked(1, 2, $leftPacked);

        // An endpoint on a later line can be represented by a packed delta
        // even when its absolute line exceeds the initial-line field width.
        $rightPacked = Span::pack(0x1FFFFF, 0x3FFF, 0x1FFFFF + 0x3FFF, 0x3FFF);
        self::assertNotNull($rightPacked);
        $right = $blank->overPacked(3, 4, $rightPacked);
        $merged = Span::merge($left, $right);
        $expected = new Span(new Position(0x1FFFFF, 0x3FFF, 1), new Position(0x1FFFFF + 0x3FFF, 0x3FFF, 4));

        self::assertTrue($expected->equals($merged));
        self::assertTrue($expected->equals(Span::merge($right, $left)));

        $nearPacked = Span::pack(1, 0, 1, 1);
        $farPacked = Span::pack(2, 2, 0x4001, 3);
        self::assertNotNull($nearPacked);
        self::assertNotNull($farPacked);
        $near = $blank->overPacked(0, 1, $nearPacked);
        $far = $blank->overPacked(10, 11, $farPacked);

        $overflow = Span::merge($near, $far);
        self::assertSame($near->start, $overflow->start);
        self::assertSame($far->end, $overflow->end);
        self::assertSame([1, 0x4001], [$overflow->start->line, $overflow->end->line]);

        $reversed = Span::merge($blank->overPacked(0, 1, $farPacked), $blank->overPacked(10, 11, $nearPacked));
        self::assertSame([2, 1], [$reversed->start->line, $reversed->end->line]);
    }

    #[Test]
    public function serializationBeforeMergePreservesSharedEndpointIdentity(): void
    {
        if (\PHP_INT_SIZE < 8) {
            self::markTestSkipped('Packed spans require a 64-bit integer.');
        }

        $blank = Span::blankPacked();
        $leftPacked = Span::pack(1, 0, 1, 1);
        $rightPacked = Span::pack(1, 2, 1, 3);
        self::assertNotNull($leftPacked);
        self::assertNotNull($rightPacked);
        $left = $blank->overPacked(0, 1, $leftPacked);
        $right = $blank->overPacked(2, 3, $rightPacked);

        // Serialization materializes the endpoints. A subsequent merge
        // must preserve the identity of the already-built positions.
        \serialize($left);
        \serialize($right);
        $merged = Span::merge($left, $right);
        self::assertSame($left->start, $merged->start);
        self::assertSame($right->end, $merged->end);

        $graph = \unserialize(\serialize([$left, $right, $merged]));
        self::assertIsArray($graph);
        self::assertInstanceOf(Span::class, $graph[0]);
        self::assertInstanceOf(Span::class, $graph[1]);
        self::assertInstanceOf(Span::class, $graph[2]);
        self::assertSame($graph[0]->start, $graph[2]->start);
        self::assertSame($graph[1]->end, $graph[2]->end);
    }

    private static function cursor(string $source): TokenCursor
    {
        $columns = (new NativeTokenStream())->columns($source);
        self::assertNotNull($columns);

        return TokenCursor::fromColumns($columns);
    }
}
