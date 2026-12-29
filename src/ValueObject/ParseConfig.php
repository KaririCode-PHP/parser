<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

use KaririCode\Parser\Enum\PhpVersion;

/**
 * Chooses what one parse() runs: binding and type checking (for a parser
 * built with a binder and a type checker), memoisation of clean trees, and
 * the budget of recovery probes and optional resource limits.
 *
 * Preconditions: `errorBudget` >= 0.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NameBinder;
 * use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
 * use KaririCode\Parser\ValueObject\ParseConfig;
 *
 * $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
 * $source = '<?php class A { public readonly int $id { get => 1; } }';
 *
 * $checked = $parser->parse($source);
 * $syntaxOnly = $parser->parse($source, new ParseConfig(typeCheck: false));
 *
 * assert($checked->hasErrors() && !$syntaxOnly->hasErrors());
 * ```
 *
 * References: ADR-002 (budget), ADR-009 (optimize). ARFA 1.3 P3: the caller
 * picks the passes it needs.
 *
 * @api
 */
final readonly class ParseConfig
{
    public function __construct(
        public bool $bind = true,
        public bool $typeCheck = true,
        public bool $optimize = false,
        public int $errorBudget = 50,
        public ?ResourceLimits $limits = null,
        public PhpVersion $targetVersion = PhpVersion::Php86,
    ) {}
}
