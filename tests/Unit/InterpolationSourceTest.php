<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Parser\Pratt\InterpolationSource;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InterpolationSourceTest extends TestCase
{
    #[Test]
    public function provenSuffixKeepsItsFirstRangeIncludingZeroAndEnd(): void
    {
        $source = new InterpolationSource('$a {$b ', Span::zero());
        self::assertNull($source->unclosedTail(0));
        $source->rememberUnclosedSuffix(0);
        $end = \strlen($source->lexeme);
        self::assertSame($end, $source->unclosedTail(0));
        self::assertSame($end, $source->unclosedTail($end));
        self::assertNull($source->unclosedTail(-1));
        self::assertNull($source->unclosedTail($end + 1));

        // An already-proven range must not shrink on a later attempt.
        $source->rememberUnclosedSuffix(2);
        self::assertSame($end, $source->unclosedTail(0));
    }

    #[Test]
    public function rejectedSuffixIsNotScannedAgain(): void
    {
        $source = new InterpolationSource('} $a ', Span::zero());
        $source->rememberUnclosedSuffix(0);
        self::assertNull($source->unclosedTail(0));

        // Even if the later suffix is eligible, the one-attempt rule bounds work.
        $source->rememberUnclosedSuffix(2);
        self::assertNull($source->unclosedTail(2));
    }

    #[Test]
    public function terminalQuoteRequiresANonemptyPrefixAndMustBeLast(): void
    {
        $source = new InterpolationSource(' "', Span::zero());
        $source->rememberUnclosedSuffix(1);
        self::assertNull($source->unclosedTail(1));

        $source = new InterpolationSource(' $a "quoted }"', Span::zero());
        $source->rememberUnclosedSuffix(0);
        self::assertNull($source->unclosedTail(0));
    }

    #[Test]
    public function relativePositionsAcrossCheckpointBoundaries(): void
    {
        $lexeme = str_repeat('a', 1022) . "\r\n" . str_repeat('b', 1023) . "\n" . 'é';
        $source = new InterpolationSource($lexeme, Span::zero());

        foreach ([
            [2050, 3, 2],
            [1023, 1, 1023],
            [1024, 2, 0],
            [2047, 2, 1023],
            [2048, 3, 0],
            [2049, 3, 1],
        ] as [$offset, $line, $column]) {
            $position = $source->relativePosition($offset);

            self::assertSame([$line, $column, $offset], [$position->line, $position->column, $position->offset]);
        }
    }

    #[Test]
    public function aLiteralAllowsThreeTimesItsLengthAndAFixedNumberOfBytes(): void
    {
        $source = new InterpolationSource(\str_repeat('a', 1000), Span::zero());
        self::assertTrue($source->mayRead());

        $source->countRead(3_000);
        $source->countRead(65_536);
        self::assertTrue($source->mayRead());

        $source->countRead(1);
        self::assertFalse($source->mayRead());
    }
}
