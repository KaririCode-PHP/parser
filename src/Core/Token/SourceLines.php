<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Token;

use KaririCode\Parser\ValueObject\Position;

/**
 * Builds the position of any byte offset of one source: the spans a parse
 * builds keep only their two offsets and ask it for a position when one is
 * read (ADR-020).
 *
 * The offset of each line's first byte is found on the first request, not
 * when the source is given: a parse whose positions nobody reads never
 * scans for lines. Reads tend to follow the source, so a request starts
 * from the line the one before found: that line or the next costs a
 * comparison or two, any other a binary search. Lines end at "\n", as
 * PhpLexer and the engine's tokenizer count them.
 *
 * Preconditions: offsets lie between 0 and the source's length.
 *
 * Thread-safety: not thread-safe; the spans of one parse share it, and a
 * request moves its line cursor. No position it returns depends on the
 * cursor.
 *
 * Side effects: none observable; the first request fills the line table.
 *
 * Example:
 *
 *     $lines = new SourceLines("<?php\necho 1;\n");
 *     $lines->position(8); // line 2, column 2, offset 8
 *
 * References: ADR-020 (lazy span positions); TokenCursor builds the spans.
 *
 * @internal
 */
final class SourceLines
{
    /** @var non-empty-list<int>|null offset of each line's first byte; null until the first request */
    private ?array $starts = null;

    /** The index in $starts of the line the last request found. */
    private int $line = 0;

    public function __construct(private readonly string $source) {}

    /** The position of byte $offset: its line from 1, its byte column from 0. */
    public function position(int $offset): Position
    {
        $starts = $this->starts ??= self::lineStarts($this->source);
        $line   = $this->line;

        if ($starts[$line] > $offset) {
            $line = self::search(starts: $starts, offset: $offset, low: 0, high: $line - 1);
        } elseif (isset($starts[$line + 1]) && $starts[$line + 1] <= $offset) {
            $line = !isset($starts[$line + 2]) || $starts[$line + 2] > $offset
                ? $line + 1
                : self::search(starts: $starts, offset: $offset, low: $line + 2, high: \count($starts) - 1);
        }

        $this->line = $line;

        return new Position(line: $line + 1, column: $offset - $starts[$line], offset: $offset);
    }

    /**
     * The last index from $low to $high whose line starts at or before
     * $offset; the caller knows one does. A recursion, not a loop: at most
     * one call per halving, and a broken bound overflows the stack instead
     * of spinning.
     *
     * @param non-empty-list<int> $starts
     */
    private static function search(array $starts, int $offset, int $low, int $high): int
    {
        if ($low >= $high) {
            return $low;
        }

        $middle = ($low + $high + 1) >> 1;

        return $starts[$middle] <= $offset
            ? self::search(starts: $starts, offset: $offset, low: $middle, high: $high)
            : self::search(starts: $starts, offset: $offset, low: $low, high: $middle - 1);
    }

    /** @return non-empty-list<int> */
    private static function lineStarts(string $source): array
    {
        $starts = [0];
        $at     = 0;

        while (($at = \strpos(haystack: $source, needle: "\n", offset: $at)) !== false) {
            $starts[] = ++$at;
        }

        return $starts;
    }
}
