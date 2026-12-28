<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Known source subtree and its destination path in a literal.
 *
 * Preconditions: normalized exact destination and source paths.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\ArraySnapshot;
 * use KaririCode\Parser\Core\Semantic\ReferenceLiteralEntry;
 *
 * // [0 => &$lines]: the whole of $lines sits under key 0
 * $entry = new ReferenceLiteralEntry(
 *     path: [0],
 *     source: '$lines',
 *     sourcePath: [],
 *     projected: ArraySnapshot::empty(),
 * );
 *
 * assert($entry->path === [0] && $entry->source === '$lines');
 * assert($entry->sourcePath === []);
 * ```
 *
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
