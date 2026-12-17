<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Value-only literal and deferred reference-bearing subtree copies.
 *
 * Preconditions: no duplicate destination keys or effectful expressions.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: a literal containing two independent source arrays.
 * References: PHP array copy-on-write.
 *
 * @experimental
 */
final readonly class ReferenceLiteralPlan
{
    /**
     * @param list<ReferenceLiteralEntry> $entries
     * @param list<ExplicitReferenceLiteralEntry> $explicitEntries
     */
    public function __construct(
        public ArraySnapshot $snapshot,
        public array $entries,
        public array $explicitEntries = [],
    ) {}
}
