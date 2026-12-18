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
 * Example: a literal item referencing an existing local variable.
 * References: PHP reference assignment semantics.
 *
 * @experimental
 */
final readonly class ExplicitReferenceLiteralEntry
{
    /** @param non-empty-list<int|string> $path */
    public function __construct(public array $path, public Node $operand) {}
}
