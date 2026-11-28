<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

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
        $pos = new Position(1, 0, 0);

        return new self($pos, $pos);
    }
}
