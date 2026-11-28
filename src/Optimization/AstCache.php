<?php

declare(strict_types=1);

namespace KaririCode\Parser\Optimization;

use KaririCode\Parser\AST\Node;

// ── AST Cache — LRU with O(1) Eviction ───────────────────────────────
//
// GAP-7:  array_key_first() eviction replaces O(n) foreach scan.
// GAP-8:  xxh3 64-bit hash key replaces crc32 32-bit (collision
//         probability reduced from 1/65536 to 1/2^64).
// GAP-9:  Source string not retained in cache entries.

final class AstCache
{
    /** @var array<string, Node> */
    private array $entries = [];

    public function __construct(
        private readonly int $capacity = 32,
    ) {}

    public function get(string $source): ?Node
    {
        $key = $this->hashKey($source);

        if (!isset($this->entries[$key])) {
            return null;
        }

        // Move to end (LRU refresh) by reinserting
        $node = $this->entries[$key];
        unset($this->entries[$key]);
        $this->entries[$key] = $node;

        return $node;
    }

    public function put(string $source, Node $ast): void
    {
        $key = $this->hashKey($source);

        // GAP-7: O(1) eviction via array_key_first()
        if (\count($this->entries) >= $this->capacity && !isset($this->entries[$key])) {
            $oldest = array_key_first($this->entries);

            if ($oldest !== null) {
                unset($this->entries[$oldest]);
            }
        }

        // GAP-9: only hash key stored — source string not retained
        $this->entries[$key] = $ast;
    }

    public function has(string $source): bool
    {
        return isset($this->entries[$this->hashKey($source)]);
    }

    public function clear(): void
    {
        $this->entries = [];
    }

    public function count(): int
    {
        return \count($this->entries);
    }

    // GAP-8: xxh3 64-bit replaces crc32 32-bit
    private function hashKey(string $source): string
    {
        return hash('xxh3', $source);
    }
}
