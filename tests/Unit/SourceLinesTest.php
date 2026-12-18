<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Token\SourceLines;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SourceLines answers every offset with the position PhpLexer counts: lines
 * end at "\n" only, columns count bytes. Its line cursor only speeds up
 * reads that follow the source; the answers do not depend on the order.
 */
final class SourceLinesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function sources(): iterable
    {
        yield 'empty' => [''];
        yield 'one line' => ['<?php echo 1;'];
        yield 'trailing newline' => ["<?php\necho 1;\n"];
        yield 'blank lines' => ["<?php\n\n\n\$a = 1;\n\n"];
        yield 'crlf counts at the newline' => ["<?php\r\necho 1;\r\n\$b;"];
        yield 'multibyte columns are bytes' => ["<?php\n\$s = 'ação';\n\$t = 1;"];
        yield 'many lines' => ['<?php' . \str_repeat("\n\$a = f(\$b);", 300)];
    }

    #[DataProvider('sources')]
    #[Test]
    public function everyOffsetInAnyOrder(string $source): void
    {
        $offsets = \range(0, \strlen($source));
        $shuffled = $offsets;
        \mt_srand(\crc32($source));
        \shuffle($shuffled);

        foreach (['forwards' => $offsets, 'backwards' => \array_reverse($offsets), 'shuffled' => $shuffled] as $order => $list) {
            $lines = new SourceLines($source);

            foreach ($list as $offset) {
                $position = $lines->position($offset);
                $newline  = \strrpos(\substr($source, 0, $offset), "\n");

                self::assertSame(
                    [1 + \substr_count(\substr($source, 0, $offset), "\n"), $newline === false ? $offset : $offset - $newline - 1, $offset],
                    [$position->line, $position->column, $position->offset],
                    \sprintf('%s, offset %d', $order, $offset),
                );
            }
        }
    }

    #[Test]
    public function farJumpsInBothDirections(): void
    {
        $source = '<?php' . \str_repeat("\n\$a;", 1000);
        $lines  = new SourceLines($source);

        foreach ([\strlen($source), 0, 3000, 6, 3001, 2996, \strlen($source) - 1, 1] as $offset) {
            self::assertSame(1 + \substr_count(\substr($source, 0, $offset), "\n"), $lines->position($offset)->line, (string) $offset);
        }
    }
}
