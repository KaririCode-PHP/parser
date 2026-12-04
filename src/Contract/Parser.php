<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;

/**
 * The parsing pipeline: source in, a ParseResult out with the tree, the
 * diagnostics of every pass and the time each pass took.
 *
 * Preconditions: none on `$source`; invalid code yields diagnostics and
 * ErrorNode spans, never an exception (ADR-002).
 *
 * Thread-safety: an implementation serves one parse at a time.
 *
 * Side effects: none outside the result, unless the configuration caches
 * ASTs (ADR-009).
 *
 * Example:
 *
 *     $result = (new PhpParser())->parse($source, new ParseConfig(typeCheck: false));
 *
 * References: ADR-002, ADR-009; SPEC-003. ARFA 1.3 P4: passes behind
 * contracts.
 *
 * @api
 */
interface Parser
{
    public function parse(string $source, ?ParseConfig $config = null): ParseResult;
}
