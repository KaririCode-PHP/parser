<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Optimization\AstCache;
use KaririCode\Parser\ValueObject\Span;

/**
 * Caches parsed ASTs by source in a bounded in-process cache and, when the
 * host passes an object with get() and set() (a PSR-16 cache, say), in that
 * cache too, under `parser.` and the SHA-224 of a versioned namespace and source: 63 characters
 * of the set PSR-16 guarantees, and a digest no crafted source can collide
 * with to poison a shared cache.
 *
 * Preconditions: the external cache, if any, stores and returns objects as
 * given; an entry that is not an AST is a miss. A tree that nests deeper
 * than MAX_DEPTH stays in the in-process cache only.
 *
 * Thread-safety: one bridge per parser; put() mutates the in-process cache.
 *
 * Side effects: put() writes to the external cache.
 *
 * Cost: before it writes, put() walks the tree once: about a sixth of the
 * time the tree took to parse, a little less than serialize() takes
 * (SPEC-004 §5.9).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Integration\KaririCodeCacheBridge;
 *
 * $source = '<?php echo 990;';
 * $cache = new KaririCodeCacheBridge();
 * assert($cache->get($source) === null);
 *
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast !== null);
 * $cache->put($source, $ast);
 *
 * assert($cache->get($source) === $ast);
 * ```
 *
 * References: ADR-008, ADR-009, ADR-012; SPEC-003. ARFA 1.3 P4: no cache
 * package required.
 *
 * @api
 */
final class KaririCodeCacheBridge
{
    /**
     * Levels a tree may nest to, as serialize() writes it, to go to the
     * external cache: each object and each nonempty array is one. On PHP 8.4,
     * serialize() takes about 1.3 KiB of C stack per level and stops near
     * 1,500 levels in the 2 MiB of a Fiber, and unserialize() refuses more
     * than unserialize_max_depth, 4096 by default. Real code nests to about
     * 50 (ADR-012).
     */
    public const int MAX_DEPTH = 512;

    private readonly AstCache $internal;

    /** @var object|null duck-typed kariricode/cache instance */
    private ?object $externalCache;

    /** @param string $cacheNamespace versions the external entries: ast-v6 trees carry their comments (ADR-015), parameter comments as PHP 8.6 binds them, the writes only PHP 8.6 accepts and the reads of $http_response_header PHP 8.5 deprecates (ADR-016), and spans that cover the parentheses of operands (ADR-001) */
    public function __construct(?object $externalCache = null, int $capacity = 32, private readonly string $cacheNamespace = 'ast-v6')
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

        if ($this->externalCache !== null && method_exists($this->externalCache, 'set') && self::fits($ast)) {
            $this->externalCache->set($this->key($source), $ast);
        }
    }

    /**
     * Whether serialize() nests the tree MAX_DEPTH levels deep at most: each
     * object and each nonempty array is a level, a span two with its
     * positions, an enum case none, and an object two paths share counts on
     * the deeper path. Each entry of $pending is the members of an object or
     * array and its level.
     */
    private static function fits(Node $ast): bool
    {
        $pending = [[(array) $ast, 1]];
        $deepest = [];

        while ($pending !== []) {
            [$members, $level] = array_pop($pending);
            $leaf              = $level;
            $next              = $level + 1;

            /** @var mixed $member Psalm reports MixedAssignment for each element of the decoded list, which the loop narrows itself (E-077). */
            foreach ($members as $member) {
                if ($member instanceof Span) {
                    $leaf = $next + 1;
                } elseif (\is_array($member) && $member !== []) {
                    $pending[] = [$member, $next];
                } elseif (\is_object($member) && self::deeper(member: $member, level: $level, deepest: $deepest)) {
                    $deepest[\spl_object_id($member)] = $next;
                    $pending[]                        = [(array) $member, $next];
                }
            }

            if ($leaf > self::MAX_DEPTH) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether serialize() makes $member, below a value at $level, a level of
     * its own deeper than the walk reached it before; an enum case is none.
     *
     * @param array<int, int> $deepest the deepest level of each object reached
     */
    private static function deeper(object $member, int $level, array $deepest): bool
    {
        $id = \spl_object_id($member);

        return !$member instanceof \UnitEnum && (!isset($deepest[$id]) || $deepest[$id] <= $level);
    }

    /** PSR-16 reserves ":" and guarantees 64 characters of [A-Za-z0-9_.]. */
    private function key(string $source): string
    {
        // Avoid a source-sized temporary string for large cache keys.
        // Keep the single-call path for small inputs.
        if (\strlen($source) < 1048576) {
            $digest = hash('sha224', \strlen($this->cacheNamespace) . ':' . $this->cacheNamespace . $source);
        } else {
            $context = \hash_init('sha224');
            \hash_update($context, \strlen($this->cacheNamespace) . ':' . $this->cacheNamespace);
            \hash_update($context, $source);
            $digest = \hash_final($context);
        }

        return 'parser.' . $digest;
    }

    /** An entry of another type, or a miss, is no AST. */
    private static function nodeOrNull(mixed $value): ?Node
    {
        return $value instanceof Node ? $value : null;
    }
}
