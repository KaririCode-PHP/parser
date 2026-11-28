<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Optimization\AstCache;

/**
 * Caches parsed ASTs by source in a bounded in-process cache and, when the
 * host passes an object with get() and set(), in that cache too, keyed by
 * the xxh3 hash of the source.
 *
 * Preconditions: the external cache, if any, stores and returns objects as
 * given; an entry that is not an AST is a miss.
 *
 * Thread-safety: one bridge per parser; put() mutates the in-process cache.
 *
 * Side effects: put() writes to the external cache.
 *
 * Example:
 *
 *     $cache = new KaririCodeCacheBridge($externalCache);
 *     $ast   = $cache->get($source) ?? $parser->parse($source)->ast;
 *
 * References: ADR-008, ADR-009; SPEC-003. ARFA 1.3 P4: no cache package
 * required.
 */
final class KaririCodeCacheBridge
{
    private readonly AstCache $internal;

    /** @var object|null duck-typed kariricode/cache instance */
    private ?object $externalCache;

    public function __construct(?object $externalCache = null, int $capacity = 32)
    {
        $this->internal      = new AstCache($capacity);
        $this->externalCache = $externalCache;
    }

    public function get(string $source): ?Node
    {
        if ($this->externalCache !== null && method_exists($this->externalCache, 'get')) {
            $cached = self::nodeOrNull($this->externalCache->get('parser:' . hash('xxh3', $source)));

            if ($cached !== null) {
                return $cached;
            }
        }

        return $this->internal->get($source);
    }

    public function put(string $source, Node $ast): void
    {
        $this->internal->put($source, $ast);

        if ($this->externalCache !== null && method_exists($this->externalCache, 'set')) {
            $key = 'parser:' . hash('xxh3', $source);
            $this->externalCache->set($key, $ast);
        }
    }

    /** An entry of another type, or a miss, is no AST. */
    private static function nodeOrNull(mixed $value): ?Node
    {
        return $value instanceof Node ? $value : null;
    }
}
