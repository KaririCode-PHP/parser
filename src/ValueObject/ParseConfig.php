<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

use KaririCode\Parser\Contract\SymbolResolver;

final readonly class ParseConfig
{
    public function __construct(
        public string          $phpVersion     = '8.4',
        public bool            $bind           = true,
        public bool            $typeCheck      = true,
        public bool            $optimize       = false,
        public bool            $incremental    = false,
        public int             $errorBudget    = 50,
        public ?SymbolResolver $symbolResolver = null,
    ) {}
}
