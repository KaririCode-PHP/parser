<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Optimization\AstCache;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\TestCase;

final class AstCacheTest extends TestCase
{
    public function testPutAndGet(): void
    {
        $cache = new AstCache(4);
        $node  = new LiteralNode(TokenKind::LiteralInteger, '42', Span::zero());

        $cache->put('source A', $node);

        self::assertSame($node, $cache->get('source A'));
    }

    public function testEvictsOldestEntry(): void
    {
        $cache = new AstCache(2);

        $cache->put('A', new LiteralNode(TokenKind::LiteralInteger, '1', Span::zero()));
        $cache->put('B', new LiteralNode(TokenKind::LiteralInteger, '2', Span::zero()));
        $cache->put('C', new LiteralNode(TokenKind::LiteralInteger, '3', Span::zero())); // evicts A

        self::assertNull($cache->get('A'));
        self::assertNotNull($cache->get('B'));
        self::assertNotNull($cache->get('C'));
        self::assertSame(2, $cache->count());
    }

    public function testLruRefresh(): void
    {
        $cache = new AstCache(2);

        $cache->put('A', new LiteralNode(TokenKind::LiteralInteger, '1', Span::zero()));
        $cache->put('B', new LiteralNode(TokenKind::LiteralInteger, '2', Span::zero()));
        $cache->get('A'); // refresh A — now B is oldest
        $cache->put('C', new LiteralNode(TokenKind::LiteralInteger, '3', Span::zero())); // evicts B

        self::assertNotNull($cache->get('A'));
        self::assertNull($cache->get('B'));
        self::assertNotNull($cache->get('C'));
    }

    public function testAHitIsTheTreeOfExactlyThatSource(): void
    {
        $cache = new AstCache(4);
        $tree  = new LiteralNode(TokenKind::LiteralInteger, '1', Span::zero());

        $cache->put('<?php 1;', $tree);
        $cache->put('123', $tree);

        self::assertNull($cache->get('<?php 1; '));
        self::assertNull($cache->get('<?php 2;'));
        self::assertTrue($cache->has('123'));
        self::assertFalse($cache->has('0123'));
        self::assertSame($tree, $cache->get('123'));
    }

    public function testPuttingAnExistingSourceRefreshesIt(): void
    {
        $cache = new AstCache(2);
        $first = new LiteralNode(TokenKind::LiteralInteger, '1', Span::zero());
        $again = new LiteralNode(TokenKind::LiteralInteger, '9', Span::zero());

        $cache->put('A', $first);
        $cache->put('B', new LiteralNode(TokenKind::LiteralInteger, '2', Span::zero()));
        $cache->put('A', $again); // A becomes the most recent, B the oldest
        $cache->put('C', new LiteralNode(TokenKind::LiteralInteger, '3', Span::zero()));

        self::assertSame($again, $cache->get('A'));
        self::assertNull($cache->get('B'));
        self::assertSame(2, $cache->count());

        $cache->clear();
        self::assertSame(0, $cache->count());
    }
}
