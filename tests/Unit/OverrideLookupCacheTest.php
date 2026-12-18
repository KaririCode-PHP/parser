<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Decl\ClassConstantNode;
use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Semantic\NoDiscardScope;
use KaririCode\Parser\Core\Semantic\OverrideLookupCache;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OverrideLookupCacheTest extends TestCase
{
    /** @param list<Node> $members */
    private static function owner(array $members = []): ClassNode
    {
        return new ClassNode('C', false, false, false, null, [], $members, [], Span::zero());
    }

    #[Test]
    public function retentionStopsAtOwnerLimitWithoutChangingResults(): void
    {
        $cache = new OverrideLookupCache();
        $scope = new NoDiscardScope('');
        $owners = [];
        for ($i = 0; $i < 65; ++$i) {
            $owner = self::owner();
            $owners[] = $owner;
            self::assertSame(['declared' => [], 'visible' => [], 'traits' => false], $cache->members($owner));
            self::assertSame([], $cache->composition($owner, $scope, []));
        }

        foreach (['members', 'compositions'] as $property) {
            $stored = (new \ReflectionProperty($cache, $property))->getValue($cache);
            self::assertIsArray($stored);
            self::assertCount(64, $stored);
        }
        self::assertSame([], $cache->composition($owners[0], $scope, []));
    }

    #[Test]
    public function entryLimitAndVisibilityPreserveExactLookup(): void
    {
        $cache = new OverrideLookupCache();
        $members = [];
        $span = Span::zero();
        $literal = new LiteralNode(TokenKind::LiteralInteger, '1', $span);
        for ($i = 0; $i < 2048; ++$i) {
            $members[] = new ClassConstantNode(Visibility::Public, 'C' . $i, $literal, null, false, $span);
        }
        $owner = self::owner($members);
        $extra = self::owner([new ClassConstantNode(Visibility::Private, 'hidden', $literal, null, false, $span)]);
        $first = $cache->members($owner);
        self::assertCount(2048, $first['declared']);
        self::assertSame($first['declared'], $first['visible']);
        self::assertSame($first, $cache->members($owner));
        self::assertSame(['declared' => ['hidden' => true], 'visible' => [], 'traits' => false], $cache->members($extra));
        $stored = (new \ReflectionProperty($cache, 'members'))->getValue($cache);
        self::assertIsArray($stored);
        self::assertCount(1, $stored);
        self::assertSame(4096, (new \ReflectionProperty($cache, 'memberEntries'))->getValue($cache));
    }
}
