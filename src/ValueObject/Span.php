<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

/**
 * Covers the source range of a token or node, from a start to an end
 * position; merge() returns the range that covers both of two spans.
 *
 * Preconditions: start is not after end.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $call = Span::merge($callee->span(), $closingParen->span);
 *
 * References: PhpLexer counts positions; LspDiagnosticBridge converts them
 * to LSP positions. ARFA 1.3 P1: values, not references.
 *
 * @api
 */
final readonly class Span
{
    public function __construct(
        public Position $start,
        public Position $end,
    ) {}

    public static function merge(self $a, self $b): self
    {
        $start = $a->start->offset <= $b->start->offset ? $a->start : $b->start;
        $end   = $a->end->offset >= $b->end->offset ? $a->end : $b->end;

        return new self($start, $end);
    }

    public static function zero(): self
    {
        $pos = new Position(line: 1, column: 0, offset: 0);

        return new self($pos, $pos);
    }
}
