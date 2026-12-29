<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Optimization;

use KaririCode\Parser\Core\AST\Node;

/**
 * A bounded least-recently-used cache of ASTs keyed by their source text,
 * so a hit is the tree of exactly that source.
 *
 * Preconditions: a non-positive capacity disables caching. The cache holds the source strings it
 * was given (PHP shares them; nothing is copied).
 *
 * Thread-safety: one cache per parser; get() and put() reorder entries.
 *
 * Side effects: none beyond its own state.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Optimization\AstCache;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $source = '<?php echo $total;';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast !== null);
 *
 * $cache = new AstCache(capacity: 64);
 * $cache->put($source, $ast);
 * assert($cache->get($source) === $ast && $cache->count() === 1);
 * assert($cache->get('<?php echo $tax;') === null);
 * ```
 *
 * References: ADR-009; ADR-012 (exact keys). ARFA 1.3 P1: cached trees are
 * immutable.
 *
 * @api
 */
final class AstCache
{
    /** @var array<array-key, Node> source => tree, least recently used first */
    private array $entries = [];

    public function __construct(
        private readonly int $capacity = 32,
    ) {}

    public function get(string $source): ?Node
    {
        $node = $this->entries[$source] ?? null;

        if ($node === null) {
            return null;
        }

        // Most recently used goes last.
        unset($this->entries[$source]);
        $this->entries[$source] = $node;

        return $node;
    }

    public function put(string $source, Node $ast): void
    {
        if ($this->capacity <= 0) {
            return;
        }

        // GAP-7: the oldest entry is the first key, O(1).
        $oldest = array_key_first($this->entries);

        if ($oldest !== null && !isset($this->entries[$source]) && \count($this->entries) >= $this->capacity) {
            unset($this->entries[$oldest]);
        }

        unset($this->entries[$source]);
        $this->entries[$source] = $ast;
    }

    public function has(string $source): bool
    {
        return isset($this->entries[$source]);
    }

    public function clear(): void
    {
        $this->entries = [];
    }

    public function count(): int
    {
        return \count($this->entries);
    }
}
