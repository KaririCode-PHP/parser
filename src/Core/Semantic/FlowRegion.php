<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Lexically scoped abrupt and exceptional continuation targets.
 *
 * Preconditions: targets belong to the current graph.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: new FlowRegion(returnTo: 1, throwTo: 1).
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
