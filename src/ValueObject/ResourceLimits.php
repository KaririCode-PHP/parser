<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

/**
 * Defines the opt-in resource ceilings for one parse: source bytes,
 * shared lexer tokens (excluding EOF), observed AST nodes, tree depth,
 * shared parser recursion, optional duration and cancellation.
 *
 * Preconditions: non-positive ceilings permit no positive work in that
 * dimension; the root has depth one. Byte limits apply to raw source.
 *
 * Thread-safety: immutable and reusable across parses.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\ValueObject\ParseConfig;
 * use KaririCode\Parser\ValueObject\ResourceLimits;
 *
 * $limits = new ResourceLimits(maxSourceBytes: 16);
 *
 * $result = (new PhpParser())->parse('<?php $total = 990 + 10;', new ParseConfig(limits: $limits));
 *
 * assert($result->hasErrors());   // the source is over the ceiling, reported as a diagnostic
 * ```
 *
 * References: SPEC-003 (bounded processing); ARFA 1.3 P3 and P5.
 *
 * @api
 */
final readonly class ResourceLimits
{
    /** @param (\Closure(): bool)|null $cancellationProbe a non-throwing cancellation probe */
    public function __construct(
        public int $maxSourceBytes = 16777216,
        public int $maxTokens = 500000,
        public int $maxNodes = 500000,
        public int $maxTreeDepth = 1024,
        public int $maxRecursionDepth = 1024,
        public ?int $maxDurationMs = null,
        public ?\Closure $cancellationProbe = null,
    ) {}
}
