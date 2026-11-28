<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

final readonly class ChangeRegion
{
    public function __construct(
        public int $startOffset,
        public int $endOffset,
    ) {}
}
