<?php

declare(strict_types=1);

namespace KaririCode\Parser\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final readonly class ParseWith
{
    public function __construct(
        public string $grammar = 'php',
        public string $phpVersion = '8.4',
    ) {}
}
