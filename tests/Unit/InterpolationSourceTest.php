<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Parser\Pratt\InterpolationSource;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\TestCase;

final class InterpolationSourceTest extends TestCase
{
    public function testRelativePositionsAcrossCheckpointBoundaries(): void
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
}
