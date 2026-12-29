<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

use KaririCode\Parser\Core\Token\SourceLines;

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
 * ```php
 * use KaririCode\Parser\ValueObject\Position;
 * use KaririCode\Parser\ValueObject\Span;
 *
 * $callee = new Span(new Position(1, 0, 0), new Position(1, 5, 5));
 * $paren  = new Span(new Position(1, 8, 8), new Position(1, 9, 9));
 *
 * $call = Span::merge($callee, $paren);
 *
 * assert($call->startOffset === 0 && $call->endOffset === 9);
 * assert($call->end->column === 9);
 * ```
 *
 * References: PhpLexer counts positions; LspDiagnosticBridge converts them
 * to LSP positions. ARFA 1.3 P1: values, not references; ADR-020: why this
 * value object is final but not readonly.
 *
 * @api
 */
final class Span
{
    private const int MAX_START_LINE   = 0x1FFFFF;
    private const int MAX_FIELD        = 0x3FFF;
    private const int SHIFT_START_LINE = 42;
    private const int SHIFT_START_COL  = 28;
    private const int SHIFT_DELTA_LINE = 14;

    /** The byte offset of the span's first byte. */
    public private(set) int $startOffset;

    /** The byte offset just past the span's last byte. */
    public private(set) int $endOffset;

    /** Where the span starts; a parsed span builds it on the first read. */
    public private(set) Position $start {
        get => $this->start ??= $this->resolve(true);
    }

    /** Where the span ends, just past its last byte; built on the first read. */
    public private(set) Position $end {
        get => $this->end ??= $this->resolve(false);
    }

    /**
     * SourceLines for an unmaterialized indexed span, a 63-bit packed int for
     * an unmaterialized streaming span, true once a lazy span has built its
     * positions (preserving `!=` against position-built spans), or null for a
     * span built directly from positions.
     */
    private SourceLines|int|bool|null $lines = null;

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
     * A blank span template for streaming packed coordinates: overPacked()
     * copies it without retaining any source buffer or allocating Positions.
     *
     * @internal PhpLexer's
     */
    public static function blankPacked(): self
    {
        $span              = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $span->lines       = 0;
        $span->startOffset = $span->endOffset = 0;

        return $span;
    }

    /**
     * Packs (startLine, startCol, endLine - startLine, endCol) into a
     * non-negative 63-bit integer, or null when coordinates exceed the range
     * or on 32-bit builds.
     *
     * @internal PhpLexer's
     */
    public static function pack(int $startLine, int $startCol, int $endLine, int $endCol): ?int
    {
        $deltaLine = $endLine - $startLine;

        if (\PHP_INT_SIZE < 8 || ($startLine | $startCol | $deltaLine | $endCol) < 0) {
            return null;
        }

        if ($startLine > self::MAX_START_LINE || ($startCol | $deltaLine | $endCol) > self::MAX_FIELD) {
            return null;
        }

        return ($startLine << self::SHIFT_START_LINE)
            | ($startCol << self::SHIFT_START_COL)
            | ($deltaLine << self::SHIFT_DELTA_LINE)
            | $endCol;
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

        return $span;
    }

    /**
     * This blank span's copy over bytes $start to $end carrying packed
     * line/column coordinates, positions unbuilt.
     *
     * @internal PhpLexer's
     */
    public function overPacked(int $start, int $end, int $packed): self
    {
        $span              = clone $this;
        $span->startOffset = $start;
        $span->endOffset   = $end;
        $span->lines       = $packed;

        return $span;
    }

    /** Translate lexer coordinates without materializing the relative endpoints.
     * @internal StringInterpolation's relative lexer spans.
     */
    public function translateFrom(Position $origin): self
    {
        $packed = $this->lines;
        if (!\is_int($packed)) {
            $start = $this->start;
            $end   = $this->end;

            return new self(
                new Position(line: $origin->line + $start->line - 1, column: $start->column + ($start->line === 1 ? $origin->column : 0), offset: $origin->offset + $start->offset),
                new Position(line: $origin->line + $end->line - 1, column: $end->column + ($end->line === 1 ? $origin->column : 0), offset: $origin->offset + $end->offset),
            );
        }

        $startLine = $packed >> self::SHIFT_START_LINE;
        $endLine = $startLine + (($packed >> self::SHIFT_DELTA_LINE) & self::MAX_FIELD);

        return new self(
            new Position(
                line: $origin->line + $startLine - 1,
                column: (($packed >> self::SHIFT_START_COL) & self::MAX_FIELD) + ($startLine === 1 ? $origin->column : 0),
                offset: $origin->offset + $this->startOffset,
            ),
            new Position(
                line: $origin->line + $endLine - 1,
                column: ($packed & self::MAX_FIELD) + ($endLine === 1 ? $origin->column : 0),
                offset: $origin->offset + $this->endOffset,
            ),
        );
    }

    /** Whether $other covers the same positions; true across the two kinds of span. */
    public function equals(self $other): bool
    {
        if ($this->startOffset !== $other->startOffset || $this->endOffset !== $other->endOffset) {
            return false;
        }

        if (\is_int($this->lines) && \is_int($other->lines)) {
            return $this->lines === $other->lines;
        }

        $start = $this->start;
        $end   = $this->end;

        return $start->line === $other->start->line && $start->column === $other->start->column
            && $end->line === $other->end->line && $end->column === $other->end->column;
    }

    public static function merge(self $a, self $b): self
    {
        $aLines = $a->lines;
        $bLines = $b->lines;

        if ($aLines instanceof SourceLines && $aLines === $bLines) {
            return self::mergeOffsets($a, $b);
        }

        if (\is_int($aLines) && \is_int($bLines)) {
            return self::mergePacked($a, $b);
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

    /** Materialises both positions on first read and drops the backing reference. */
    private function resolve(bool $wantStart): Position
    {
        $lines = $this->lines;

        if ($lines instanceof SourceLines) {
            $start = $lines->position($this->startOffset);
            $end   = $lines->position($this->endOffset);
        } elseif (\is_int($lines)) {
            $startLine = $lines >> self::SHIFT_START_LINE;
            $startCol  = ($lines >> self::SHIFT_START_COL) & self::MAX_FIELD;
            $deltaLine = ($lines >> self::SHIFT_DELTA_LINE) & self::MAX_FIELD;
            $endCol    = $lines & self::MAX_FIELD;
            $start     = new Position(line: $startLine, column: $startCol, offset: $this->startOffset);
            $end       = new Position(line: $startLine + $deltaLine, column: $endCol, offset: $this->endOffset);
        } else {
            throw new \LogicException('A span built from positions has both');
        }

        $this->start = $start;
        $this->end   = $end;
        $this->lines = true;

        return $wantStart ? $start : $end;
    }

    /** Two unmaterialized spans of one indexed parse: offsets decide, no position is built. */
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

        return $a->over($start, $end);
    }

    /** Two unmaterialized packed spans: merges coordinates without allocating Positions when in range. */
    private static function mergePacked(self $a, self $b): self
    {
        $first = $a->startOffset <= $b->startOffset ? $a : $b;
        $last  = $a->endOffset >= $b->endOffset ? $a : $b;

        if ($first === $last) {
            return $first;
        }

        /** @var int $firstPacked a packed span keeps its lines as an int, which the property types as any form (E-077). */
        $firstPacked = $first->lines;
        /** @var int $lastPacked a packed span keeps its lines as an int, which the property types as any form (E-077). */
        $lastPacked  = $last->lines;
        // Both packed operands have already passed the field-width checks.
        // Only the distance between the selected endpoints can overflow.
        $deltaLine = ($lastPacked >> self::SHIFT_START_LINE)
            + (($lastPacked >> self::SHIFT_DELTA_LINE) & self::MAX_FIELD)
            - ($firstPacked >> self::SHIFT_START_LINE);

        if (\PHP_INT_SIZE >= 8 && ($deltaLine & self::MAX_FIELD) === $deltaLine) {
            $span              = clone $a;
            $span->startOffset = $first->startOffset;
            $span->endOffset   = $last->endOffset;
            $span->lines       = (($firstPacked >> self::SHIFT_START_COL) << self::SHIFT_START_COL)
                | ($deltaLine << self::SHIFT_DELTA_LINE)
                | ($lastPacked & self::MAX_FIELD);

            return $span;
        }

        return new self($first->start, $last->end);
    }
}
