<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

use KaririCode\Parser\Token\SourceLines;

/**
 * Covers the source range of a token or node, from a start to an end
 * position; merge() returns the range that covers both of two spans.
 *
 * A span built from two positions holds them. A span a parse builds holds
 * only its two byte offsets and its source's lines, and builds each
 * position the first time it is read (ADR-020): most spans of a tree are
 * never read, and building their lines and columns was a fifth of a parse.
 * Both kinds read, serialize, print and compare by equals() the same; `==`
 * tells a parsed span from one built from positions, so compare spans with
 * equals().
 *
 * Preconditions: start is not after end.
 *
 * Thread-safety: immutable once built; reading a position fills a cache
 * on first read, which changes no observable value.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $call = Span::merge($callee->span(), $closingParen->span);
 *     $call->startOffset; // no position built
 *     $call->start->line; // built now, kept for the next read
 *
 * References: PhpLexer counts positions; LspDiagnosticBridge converts them
 * to LSP positions. ARFA 1.3 P1: values, not references; ADR-020: why this
 * value object is final but not readonly.
 *
 * @api
 */
final class Span
{
    /** The byte offset of the span's first byte. */
    public private(set) int $startOffset;

    /** The byte offset just past the span's last byte. */
    public private(set) int $endOffset;

    /** Where the span starts; a parsed span builds it on the first read. */
    public private(set) Position $start {
        get => $this->start ??= ($this->lines ?? throw new \LogicException('A span built from positions has both'))->position($this->startOffset);
    }

    /** Where the span ends, just past its last byte; built on the first read. */
    public private(set) Position $end {
        get => $this->end ??= ($this->lines ?? throw new \LogicException('A span built from positions has both'))->position($this->endOffset);
    }

    /** A parsed span's source lines; null for a span built from positions. */
    private ?SourceLines $lines = null;

    /** The blank span a parsed span was copied from (over()); null otherwise. */
    private ?self $blank = null;

    public function __construct(Position $start, Position $end)
    {
        $this->start       = $start;
        $this->end         = $end;
        $this->startOffset = $start->offset;
        $this->endOffset   = $end->offset;
    }

    /**
     * A span of $lines with no range yet: over() copies it for each range a
     * parse needs.
     *
     * @internal TokenCursor's
     */
    public static function blank(SourceLines $lines): self
    {
        $span        = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $span->lines = $lines;

        // Initialized offsets: PHP writes an uninitialized typed property
        // through its slow path, and every copy over() makes inherits them.
        $span->startOffset = $span->endOffset = 0;

        return $span;
    }

    /**
     * This blank span's copy over bytes $start to $end, positions unbuilt.
     *
     * @internal TokenCursor's
     */
    public function over(int $start, int $end): self
    {
        $span              = clone $this;
        $span->startOffset = $start;
        $span->endOffset   = $end;
        $span->blank       = $this;

        return $span;
    }

    /** Whether $other covers the same positions; true across the two kinds of span. */
    public function equals(self $other): bool
    {
        if ($this->startOffset !== $other->startOffset || $this->endOffset !== $other->endOffset) {
            return false;
        }

        $start = $this->start;
        $end   = $this->end;

        return $start->line === $other->start->line && $start->column === $other->start->column
            && $end->line === $other->end->line && $end->column === $other->end->column;
    }

    public static function merge(self $a, self $b): self
    {
        if ($a->lines !== null && $a->lines === $b->lines) {
            return self::mergeOffsets(a: $a, b: $b);
        }

        return new self($a->startOffset <= $b->startOffset ? $a->start : $b->start, $a->endOffset >= $b->endOffset ? $a->end : $b->end);
    }

    public static function zero(): self
    {
        $pos = new Position(line: 1, column: 0, offset: 0);

        return new self($pos, $pos);
    }

    /**
     * The two positions, as a span built from positions serializes: a cached
     * tree reads the same whichever kind of span it was written with.
     *
     * @return array{start: Position, end: Position}
     */
    public function __serialize(): array
    {
        return ['start' => $this->start, 'end' => $this->end];
    }

    /** @param array{start: Position, end: Position} $data */
    public function __unserialize(array $data): void
    {
        $this->start       = $data['start'];
        $this->end         = $data['end'];
        $this->startOffset = $data['start']->offset;
        $this->endOffset   = $data['end']->offset;
    }

    /** @return array{start: Position, end: Position} */
    public function __debugInfo(): array
    {
        return ['start' => $this->start, 'end' => $this->end];
    }

    /** Two spans of one parse: offsets decide, no position is built. */
    private static function mergeOffsets(self $a, self $b): self
    {
        $start = $a->startOffset <= $b->startOffset ? $a->startOffset : $b->startOffset;
        $end   = $a->endOffset >= $b->endOffset ? $a->endOffset : $b->endOffset;

        if ($start === $a->startOffset && $end === $a->endOffset) {
            return $a;
        }

        if ($start === $b->startOffset && $end === $b->endOffset) {
            return $b;
        }

        return ($a->blank ?? $a)->over($start, $end);
    }
}
