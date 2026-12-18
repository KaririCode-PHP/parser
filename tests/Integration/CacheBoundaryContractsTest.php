<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Integration\KaririCodeCacheBridge;
use KaririCode\Parser\Core\Optimization\AstCache;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CacheBoundaryContractsTest extends TestCase
{
    #[Test]
    public function defaultCapacityOfBothCacheLayersIsExactly32(): void
    {
        $internal = new AstCache();
        $bridge = new KaririCodeCacheBridge();
        $tree = self::tree('1');

        for ($i = 0; $i < 32; ++$i) {
            $source = 'source-' . $i;
            $internal->put($source, $tree);
            $bridge->put($source, $tree);
            self::assertSame($i + 1, $internal->count());
        }

        self::assertSame($tree, $internal->get('source-0'));
        self::assertSame($tree, $bridge->get('source-0'));
        $internal->put('source-32', $tree);
        $bridge->put('source-32', $tree);
        self::assertSame(32, $internal->count());
        self::assertNull($internal->get('source-1'));
        self::assertNull($bridge->get('source-1'));
        self::assertSame($tree, $internal->get('source-0'));
        self::assertSame($tree, $bridge->get('source-0'));
        self::assertSame($tree, $internal->get('source-32'));
        self::assertSame($tree, $bridge->get('source-32'));
    }

    /** @return iterable<string, array{int}> */
    public static function disabledCapacities(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
    }

    #[DataProvider('disabledCapacities')]
    #[Test]
    public function nonPositiveCapacityDoesNotRetainTrees(int $capacity): void
    {
        $cache = new AstCache($capacity);
        $bridge = new KaririCodeCacheBridge(capacity: $capacity);
        foreach (['', '0', 'source'] as $source) {
            $cache->put($source, self::tree('1'));
            $bridge->put($source, self::tree('1'));
            self::assertSame(0, $cache->count());
            self::assertFalse($cache->has($source));
            self::assertNull($cache->get($source));
            self::assertNull($bridge->get($source));
        }
    }

    #[Test]
    public function replacingOldestAtCapacityDoesNotEvictOtherEntries(): void
    {
        $cache = new AstCache(2);
        $a = self::tree('1');
        $b = self::tree('2');
        $replacement = self::tree('3');
        $cache->put('', $a);
        $cache->put('0', $b);
        $cache->put('', $replacement);
        self::assertSame(2, $cache->count());
        self::assertTrue($cache->has('0'));
        self::assertNull($cache->get('missing'));
        $cache->put('00', $a);
        self::assertFalse($cache->has('0'));
        self::assertSame($replacement, $cache->get(''));
        self::assertSame($a, $cache->get('00'));
        $cache->clear();
        self::assertSame(0, $cache->count());
        self::assertNull($cache->get(''));
        self::assertNull($cache->get('00'));
        $cache->put('0', $b);
        self::assertSame($b, $cache->get('0'));
    }

    #[Test]
    public function namespaceBoundaryAndNonNodeExternalEntryFallback(): void
    {
        $external = new class {
            /** @var array<string, mixed> */
            public array $entries = [];

            public function get(string $key): mixed
            {
                return $this->entries[$key] ?? null;
            }

            public function set(string $key, mixed $value): void
            {
                $this->entries[$key] = $value;
            }
        };
        $left = new KaririCodeCacheBridge(externalCache: $external, capacity: 1, cacheNamespace: 'a');
        $right = new KaririCodeCacheBridge(externalCache: $external, capacity: 1, cacheNamespace: 'ab');
        $first = self::tree('1');
        $second = self::tree('2');
        $left->put('bc', $first);
        $right->put('c', $second);
        self::assertCount(2, $external->entries);
        $key = 'parser.' . hash('sha224', '1:abc');
        self::assertSame($first, $external->entries[$key]);
        self::assertSame($second, $external->entries['parser.' . hash('sha224', '2:abc')]);
        $external->entries[$key] = false;
        self::assertSame($first, $left->get('bc'));
        self::assertNull((new KaririCodeCacheBridge(externalCache: $external, cacheNamespace: 'a'))->get('bc'));
        self::assertSame($second, $right->get('c'));
    }

    #[Test]
    public function cachedSyntaxCannotBypassResourceLimitsOrTargetValidation(): void
    {
        $cache = new AstCache();
        $parser = new PhpParser(cache: $cache);
        $source = '<?php const X = (int) "42";';
        $new = new ParseConfig(bind: false, typeCheck: false, optimize: true, targetVersion: PhpVersion::Php85);
        $old = new ParseConfig(bind: false, typeCheck: false, optimize: true, targetVersion: PhpVersion::Php84);
        $initial = $parser->parse($source, $new);
        self::assertFalse($initial->hasErrors());
        self::assertInstanceOf(Node::class, $initial->ast);
        self::assertSame($initial->ast, $cache->get($source));
        $legacy = $parser->parse($source, $old);
        self::assertSame($initial->ast, $legacy->ast);
        self::assertTrue($legacy->hasErrors());
        self::assertArrayNotHasKey(PassKind::Lex->name, $legacy->passTimings);
        self::assertArrayNotHasKey(PassKind::Parse->name, $legacy->passTimings);
        $limited = $parser->parse($source, new ParseConfig(bind: false, typeCheck: false, optimize: true, limits: new ResourceLimits(maxTokens: 1)));
        self::assertNull($limited->ast);
        self::assertTrue($limited->hasErrors());
        self::assertSame($initial->ast, $cache->get($source));
        $fresh = $parser->parse($source, $new);
        self::assertFalse($fresh->hasErrors());
        self::assertSame($initial->ast, $fresh->ast);
        self::assertFalse($initial->hasErrors());
    }

    #[Test]
    public function externalCacheKeyRemainsIdenticalAcrossLargeSourceBoundary(): void
    {
        $external = new class {
            /** @var array<string, mixed> */
            public array $entries = [];

            public function get(string $key): mixed
            {
                return $this->entries[$key] ?? null;
            }

            public function set(string $key, mixed $value): void
            {
                $this->entries[$key] = $value;
            }
        };
        $namespace = "ast\0:v6";
        $bridge = new KaririCodeCacheBridge(externalCache: $external, capacity: 0, cacheNamespace: $namespace);
        $tree = self::tree('1');

        foreach ([0, 1, 2, 128, 1048575, 1048576, 1048577, 4194304] as $length) {
            $source = \str_repeat('x', \max(0, $length - 2)) . \substr(string: "\0\xff", offset: 0, length: $length);
            $expected = 'parser.' . hash('sha224', \strlen($namespace) . ':' . $namespace . $source);
            $bridge->put($source, $tree);
            self::assertSame(63, \strlen($expected));
            self::assertSame($tree, $external->entries[$expected]);
            self::assertSame($tree, $bridge->get($source));
        }

        self::assertCount(8, $external->entries);
    }

    #[Test]
    public function largeExternalCacheKeysDoNotAllocateASourceSizedTemporary(): void
    {
        $external = new class {
            public function get(string $key): mixed
            {
                return null;
            }
        };
        $bridge = new KaririCodeCacheBridge(externalCache: $external, capacity: 0);

        foreach ([1048576, 4194304] as $length) {
            $source = \str_repeat('x', $length);
            \memory_reset_peak_usage();
            $before = \memory_get_usage();
            $result = $bridge->get($source);
            $peakDelta = \memory_get_peak_usage() - $before;

            self::assertNull($result);
            // Generous headroom for the cache call; below a source-sized copy
            // even at the exact 1 MiB boundary. Live heap, not allocator pages.
            self::assertLessThan(524288, $peakDelta, 'key allocation at ' . $length);
        }
    }

    private static function tree(string $value): LiteralNode
    {
        return new LiteralNode(TokenKind::LiteralInteger, $value, Span::zero());
    }
}
