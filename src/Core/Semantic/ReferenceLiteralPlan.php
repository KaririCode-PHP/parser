<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Value-only literal and deferred reference-bearing subtree copies.
 *
 * Preconditions: no duplicate destination keys or effectful expressions.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\ArraySnapshot;
 * use KaririCode\Parser\Core\Semantic\ReferenceLiteralEntry;
 * use KaririCode\Parser\Core\Semantic\ReferenceLiteralPlan;
 *
 * $lines = new ReferenceLiteralEntry([0], '$lines', [], ArraySnapshot::empty());
 * $taxes = new ReferenceLiteralEntry([1], '$taxes', [], ArraySnapshot::empty());
 *
 * $plan = new ReferenceLiteralPlan(snapshot: ArraySnapshot::empty(), entries: [$lines, $taxes]);
 *
 * assert(count($plan->entries) === 2 && $plan->explicitEntries === []);
 * ```
 *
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
