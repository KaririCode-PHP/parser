<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Integration\KaririCodeCacheBridge;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\TestCase;

final class KaririCodeCacheBridgeTest extends TestCase
{
    public function testWithoutAnExternalCacheTheInProcessCacheAnswers(): void
    {
        $bridge = new KaririCodeCacheBridge(capacity: 1);
        $tree   = new LiteralNode(TokenKind::LiteralInteger, '1', Span::zero());

        self::assertNull($bridge->get('<?php 1;'));

        $bridge->put('<?php 1;', $tree);
        self::assertSame($tree, $bridge->get('<?php 1;'));

        $bridge->put('<?php 2;', $tree);
        self::assertNull($bridge->get('<?php 1;'), 'capacity 1 evicted the first source');
    }

    public function testTheExternalCacheGetsPsr16SafeKeysFromASha224Digest(): void
    {
        $external = new class {
            /** @var array<string, mixed> */
            public array $entries = [];

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->entries[$key] ?? $default;
            }

            public function set(string $key, mixed $value): bool
            {
                $this->entries[$key] = $value;

                return true;
            }
        };
        $tree   = new LiteralNode(TokenKind::LiteralInteger, '1', Span::zero());
        $bridge = new KaririCodeCacheBridge($external);

        $bridge->put('<?php 1;', $tree);

        $key = 'parser.' . hash('sha224', '6:ast-v4<?php 1;');
        self::assertSame([$key], array_keys($external->entries));
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_.]{1,64}\z/', $key);
        self::assertSame($tree, (new KaririCodeCacheBridge($external))->get('<?php 1;'), 'another process finds it');
        self::assertNull((new KaririCodeCacheBridge($external, cacheNamespace: 'ast-v3'))->get('<?php 1;'), 'a tree cached before PHP 8.6 parameter comments and writes is not served');
    }

    public function testAnExternalEntryThatIsNotATreeIsAMiss(): void
    {
        $external = new class {
            public function get(string $key, mixed $default = null): mixed
            {
                return 'not a tree';
            }
        };

        self::assertNull((new KaririCodeCacheBridge($external))->get('<?php 1;'));
    }
}
