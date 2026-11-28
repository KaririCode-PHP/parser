<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Optimization\AstCache;

// ── Cache Bridge ─────────────────────────────────────────────────────
//
// Duck-typed bridge to kariricode/cache. Wraps AstCache with
// ecosystem cache contract if available, falls back to internal.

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
