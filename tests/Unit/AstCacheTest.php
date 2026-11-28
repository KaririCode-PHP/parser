<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Optimization\AstCache;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\TestCase;

final class AstCacheTest extends TestCase
{
    public function testPutAndGet(): void
    {
        $cache = new AstCache(4);
        $node  = new LiteralNode(TokenKind::LiteralInteger, '42', Span::zero());

        $cache->put('source A', $node);

        $this->assertSame($node, $cache->get('source A'));
    }

    public function testEvictsOldestEntry(): void
    {
        $cache = new AstCache(2);

        $cache->put('A', new LiteralNode(TokenKind::LiteralInteger, '1', Span::zero()));
        $cache->put('B', new LiteralNode(TokenKind::LiteralInteger, '2', Span::zero()));
        $cache->put('C', new LiteralNode(TokenKind::LiteralInteger, '3', Span::zero())); // evicts A

        $this->assertNull($cache->get('A'));
        $this->assertNotNull($cache->get('B'));
        $this->assertNotNull($cache->get('C'));
        $this->assertSame(2, $cache->count());
    }

    public function testLruRefresh(): void
    {
        $cache = new AstCache(2);

        $cache->put('A', new LiteralNode(TokenKind::LiteralInteger, '1', Span::zero()));
        $cache->put('B', new LiteralNode(TokenKind::LiteralInteger, '2', Span::zero()));
        $cache->get('A'); // refresh A — now B is oldest
        $cache->put('C', new LiteralNode(TokenKind::LiteralInteger, '3', Span::zero())); // evicts B

        $this->assertNotNull($cache->get('A'));
        $this->assertNull($cache->get('B'));
        $this->assertNotNull($cache->get('C'));
    }
}
