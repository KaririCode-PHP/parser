<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;

interface Parser
{
    public function parse(string $source, ?ParseConfig $config = null): ParseResult;
}
