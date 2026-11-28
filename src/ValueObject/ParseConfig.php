<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

use KaririCode\Parser\Contract\SymbolResolver;

/**
 * Chooses what one parse() runs: binding and type checking (for a parser
 * built with a binder and a type checker), memoisation of clean trees, and
 * the budget of recovery probes.
 *
 * Preconditions: `errorBudget` >= 0.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $result = $parser->parse($source, new ParseConfig(typeCheck: false, optimize: true));
 *
 * References: ADR-002 (budget), ADR-009 (optimize). ARFA 1.3 P3: the caller
 * picks the passes it needs.
 */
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
