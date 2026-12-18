<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Known source subtree and its destination path in a literal.
 *
 * Preconditions: normalized exact destination and source paths.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: an embedded local array under literal key zero.
 * References: PHP array value semantics.
 *
 * @experimental
 */
final readonly class ReferenceLiteralEntry
{
    /**
     * @param non-empty-list<int|string> $path
     * @param list<int|string> $sourcePath
     */
    public function __construct(
        public array $path,
        public string $source,
        public array $sourcePath,
        public ArraySnapshot $projected,
    ) {}
}
