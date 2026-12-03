<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Optimization\AstCache;

/**
 * Caches parsed ASTs by source in a bounded in-process cache and, when the
 * host passes an object with get() and set() (a PSR-16 cache, say), in that
 * cache too, under `parser.` and the SHA-224 of a versioned namespace and source: 63 characters
 * of the set PSR-16 guarantees, and a digest no crafted source can collide
 * with to poison a shared cache.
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

    /** @param string $cacheNamespace versions the external entries: ast-v4 trees carry their comments (ADR-015), parameter comments as PHP 8.6 binds them and the writes only PHP 8.6 accepts (ADR-016) */
    public function __construct(?object $externalCache = null, int $capacity = 32, private readonly string $cacheNamespace = 'ast-v4')
    {
        $this->internal      = new AstCache($capacity);
        $this->externalCache = $externalCache;
    }

    public function get(string $source): ?Node
    {
        if ($this->externalCache !== null && method_exists($this->externalCache, 'get')) {
            $cached = self::nodeOrNull($this->externalCache->get($this->key($source)));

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
            $this->externalCache->set($this->key($source), $ast);
        }
    }

    /** PSR-16 reserves ":" and guarantees 64 characters of [A-Za-z0-9_.]. */
    private function key(string $source): string
    {
        return 'parser.' . hash('sha224', \strlen($this->cacheNamespace) . ':' . $this->cacheNamespace . $source);
    }

    /** An entry of another type, or a miss, is no AST. */
    private static function nodeOrNull(mixed $value): ?Node
    {
        return $value instanceof Node ? $value : null;
    }
}
