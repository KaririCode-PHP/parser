<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

final readonly class Position
{
    public function __construct(
        public int $line,
        public int $column,
        public int $offset,
    ) {}
}
