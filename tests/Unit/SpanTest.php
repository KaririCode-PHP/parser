<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Lexer\NativeTokenStream;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\TestCase;

/**
 * A parsed span holds two offsets and builds each position on its first
 * read (ADR-020); a span built from positions holds them. Both read,
 * serialize, print and compare by equals() the same; `==` tells them apart.
 */
final class SpanTest extends TestCase
{
    private const string SOURCE = "<?php\nfunction f(\$a) {\n    return \$a + 1;\n}\n";

    public function testAParsedSpanBuildsEachPositionOnceOnRead(): void
    {
        $span = self::cursor(self::SOURCE)->spanOf(4);

        self::assertSame([17, 19], [$span->startOffset, $span->endOffset]);
        self::assertSame([2, 11, 17], [$span->start->line, $span->start->column, $span->start->offset]);
        self::assertSame([2, 13, 19], [$span->end->line, $span->end->column, $span->end->offset]);
        self::assertSame($span->start, $span->start, 'kept for the next read');
    }

    public function testEveryNodeSpanReadsAsTheSourceCountsIt(): void
    {
        $result = (new PhpParser())->parse(self::SOURCE);
        $seen   = 0;
        $walk   = static function (mixed $node) use (&$walk, &$seen): void {
            if (!$node instanceof \KaririCode\Parser\AST\Node) {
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

    public function testEqualsAcrossTheTwoKindsAndEqualityOperatorDoesNot(): void
    {
        $parsed = self::cursor(self::SOURCE)->spanOf(4);
        $built  = new Span(new Position(line: 2, column: 11, offset: 17), new Position(line: 2, column: 13, offset: 19));

        self::assertTrue($parsed->equals($built));
        self::assertTrue($built->equals($parsed));
        self::assertNotEquals($built, $parsed, 'a parsed span keeps its source lines');
        self::assertFalse($parsed->equals(new Span(new Position(line: 2, column: 11, offset: 17), new Position(line: 2, column: 14, offset: 20))));
        self::assertFalse($parsed->equals(new Span(new Position(line: 3, column: 11, offset: 17), new Position(line: 3, column: 13, offset: 19))), 'same offsets, other lines');
    }

    public function testSerializesAsTheSpanItsPositionsBuild(): void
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

    public function testMergeOfOneParsesSpansKeepsACoveringOperand(): void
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

    public function testMergeAcrossKindsBuildsFromPositions(): void
    {
        $parsed = self::cursor(self::SOURCE)->spanOf(4);
        $after  = new Span(new Position(line: 3, column: 4, offset: 27), new Position(line: 3, column: 10, offset: 33));
        $merged = Span::merge($parsed, $after);

        self::assertSame([2, 11, 3, 10], [$merged->start->line, $merged->start->column, $merged->end->line, $merged->end->column]);
        self::assertSame($after->end, $merged->end);
    }

    public function testNothingOutsideTheSpanWritesIt(): void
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

    private static function cursor(string $source): TokenCursor
    {
        $columns = (new NativeTokenStream())->columns($source);
        self::assertNotNull($columns);

        return TokenCursor::fromColumns($columns);
    }
}
