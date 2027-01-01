<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser\Pratt;

use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;

/**
 * Byte positions within one string literal, translated to its enclosing source.
 * Checkpoints bound local scans and space even when almost every byte is a newline.
 *
 * Preconditions: offsets are within the lexeme, including its end.
 * Thread-safety: the index belongs to one interpolation parse.
 * Side effects: a lookup may extend the index.
 * Example: $source->position(1) locates the first byte after an opening quote.
 * References: StringInterpolation and ADR-020.
 *
 * @internal
 */
final class InterpolationSource
{
    private const int STRIDE = 1024;

    /** Bytes that failed fragments may read again beside twice the literal: enough for all of them in a short one. */
    private const int RETRY_BYTES = 65_536;

    /** @var non-empty-list<array{int, int}> Line number and line start at each byte checkpoint. */
    private array $checkpoints = [[1, 0]];

    /** @var array{int, int}|false|null Proven suffix and terminal offset; false when rejected. */
    private array|false|null $unclosedSuffix = null;

    /** Bytes that the fragments of this literal have read so far. */
    private int $read = 0;

    public function __construct(
        public readonly string $lexeme,
        public readonly Span $span,
    ) {}

    public function position(int $offset): Position
    {
        [$line, $lineStart] = $this->coordinates($offset);
        $start = $this->span->start;

        return new Position(
            line: $start->line + $line - 1,
            column: $offset - $lineStart + ($line === 1 ? $start->column : 0),
            offset: $start->offset + $offset,
        );
    }

    public function relativePosition(int $offset): Position
    {
        [$line, $lineStart] = $this->coordinates($offset);

        return new Position(line: $line, column: $offset - $lineStart, offset: $offset);
    }

    /**
     * Whether another fragment may be read. Code that does not close is read
     * to the end of the literal, once for each `{$` in it, so many of them
     * would cost the square of the length. Closed code is read once, so a
     * valid literal never reads more than its length.
     */
    public function mayRead(): bool
    {
        return $this->read <= 3 * \strlen($this->lexeme) + self::RETRY_BYTES;
    }

    public function countRead(int $bytes): void
    {
        $this->read += $bytes;
    }

    /**
     * After a failed unbudgeted fragment, recognize a suffix that cannot
     * close and whose skipped bytes cannot emit lexer diagnostics. A lone
     * terminal quote is still scanned by the lexer on every retry.
     */
    public function rememberUnclosedSuffix(int $from): void
    {
        if ($this->unclosedSuffix !== null) {
            return;
        }

        $this->unclosedSuffix = false;
        $source = $this->lexeme;
        $length = \strlen($source);
        $tail   = $from + \strspn(string: $source, characters: " \t\r\n{\$abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_", offset: $from);

        if ($tail === $length || ($tail === $length - 1
            && $tail > $from
            && \in_array(needle: $source[$tail], haystack: ['"', "'", '`'], strict: true)
            && \in_array(needle: $source[$tail - 1], haystack: [" ", "\t", "\r", "\n", "{"], strict: true)
            && \stripos(haystack: $source, needle: '__halt_compiler', offset: $from) === false)) {
            $this->unclosedSuffix = [$from, $tail];
        }
    }

    /** A proven suffix's remaining lexer offset, or null if not proven. */
    public function unclosedTail(int $from): ?int
    {
        $suffix = $this->unclosedSuffix;

        return \is_array($suffix) && $from >= $suffix[0] && $from <= $suffix[1] ? $suffix[1] : null;
    }

    /** @return array{int, int} The relative line number and the offset of its first byte. */
    private function coordinates(int $offset): array
    {
        $block = intdiv($offset, self::STRIDE);
        for ($next = count($this->checkpoints); $next <= $block; ++$next) {
            $from = ($next - 1) * self::STRIDE;
            $this->checkpoints[] = $this->scan(origin: $this->checkpoints[$next - 1], from: $from, to: $from + self::STRIDE);
        }

        return $this->scan(origin: $this->checkpoints[$block], from: $block * self::STRIDE, to: $offset);
    }

    /**
     * @param array{int, int} $origin
     * @return array{int, int}
     */
    private function scan(array $origin, int $from, int $to): array
    {
        $lines = \substr_count(haystack: $this->lexeme, needle: "\n", offset: $from, length: $to - $from);
        if ($lines === 0) {
            return $origin;
        }

        // The count guarantees a match in this block. Limit the reverse search to [0, $to).
        $lastNewline = \strrpos(haystack: $this->lexeme, needle: "\n", offset: $to - 1 - \strlen($this->lexeme));

        return [$origin[0] + $lines, (int) $lastNewline + 1];
    }
}
