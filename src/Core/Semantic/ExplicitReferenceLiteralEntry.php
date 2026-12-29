<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Node;

/**
 * Explicit by-reference operand and its destination path in a literal.
 *
 * Preconditions: exact initialized non-array source, resolved by the transfer.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\ArrayUnpackPlan;
 * use KaririCode\Parser\Core\Semantic\ExplicitReferenceLiteralEntry;
 *
 * $operand = (new PhpParser())->parse('<?php $total;')->ast?->children()[0]->children()[0];
 * assert($operand !== null);
 *
 * $plan = ArrayUnpackPlan::empty()->writeExplicit('total', $operand);
 * $entry = $plan?->explicitEntries['total'];
 * assert($entry instanceof ExplicitReferenceLiteralEntry);
 * assert($entry->path === ['total'] && $entry->operand === $operand);
 * ```
 *
 * References: PHP reference assignment semantics.
 *
 * @experimental
 */
final readonly class ExplicitReferenceLiteralEntry
{
    /** @param non-empty-list<int|string> $path */
    public function __construct(public array $path, public Node $operand) {}
}
