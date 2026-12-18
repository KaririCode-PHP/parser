<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Optimization\IncrementalParser;
use KaririCode\Parser\ValueObject\ChangeRegion;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class IncrementalParserTest extends TestCase
{
    #[Test]
    public function anEditWidensToTheEnclosingStatementBoundaries(): void
    {
        $source = '<?php $a = 1; $total = $a + 2; echo $total;';
        //          0123456789012345678901234567890123456789012
        $region = (new IncrementalParser())->expandToBoundary($source, new ChangeRegion(startOffset: 24, endOffset: 25));

        self::assertSame([12, 29], [$region->startOffset, $region->endOffset]);
        self::assertSame(';', $source[$region->startOffset]);
        self::assertSame(';', $source[$region->endOffset]);
    }

    #[Test]
    public function bracesAndNewlinesAreBoundariesToo(): void
    {
        $parser = new IncrementalParser();

        $braces = $parser->expandToBoundary('<?php if ($x) { foo(); }', new ChangeRegion(startOffset: 17, endOffset: 18));
        self::assertSame([14, 21], [$braces->startOffset, $braces->endOffset]);

        $lines = $parser->expandToBoundary("<?php\nfoo()\nbar()", new ChangeRegion(startOffset: 8, endOffset: 8));
        self::assertSame([5, 11], [$lines->startOffset, $lines->endOffset]);
    }

    #[Test]
    public function emptyDocumentAndOutOfRangeStart(): void
    {
        $parser = new IncrementalParser();
        $empty  = $parser->expandToBoundary('', new ChangeRegion(0, 0));
        $end    = $parser->expandToBoundary('x', new ChangeRegion(10, 20));

        self::assertSame([0, 0], [$empty->startOffset, $empty->endOffset]);
        self::assertSame([0, 0], [$end->startOffset, $end->endOffset]);
    }

    #[Test]
    public function theRegionStaysInsideTheSource(): void
    {
        $parser = new IncrementalParser();

        $start = $parser->expandToBoundary('abc', new ChangeRegion(startOffset: 0, endOffset: 0));
        self::assertSame([0, 2], [$start->startOffset, $start->endOffset]);

        $end = $parser->expandToBoundary('abcdef', new ChangeRegion(startOffset: 4, endOffset: 9));
        self::assertSame([0, 5], [$end->startOffset, $end->endOffset]);
    }
}
