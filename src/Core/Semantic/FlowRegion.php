<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Lexically scoped abrupt and exceptional continuation targets.
 *
 * Preconditions: targets belong to the current graph.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\FlowRegion;
 *
 * $outside = new FlowRegion(returnTo: 1, throwTo: 1);
 * // inside a try block, a throw goes to the catch vertex instead of the function exit
 * $insideTry = new FlowRegion(returnTo: $outside->returnTo, throwTo: 7, implicitExceptions: true);
 *
 * assert($insideTry->returnTo === 1 && $insideTry->throwTo === 7);
 * assert(!$outside->implicitExceptions);
 * ```
 *
 * References: structured exceptional control-flow graphs.
 *
 * @experimental
 */
final readonly class FlowRegion
{
    public function __construct(
        public int $returnTo,
        public int $throwTo,
        public bool $implicitExceptions = false,
    ) {}
}
