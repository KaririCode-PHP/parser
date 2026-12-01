<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Decl\ClassNode;
use KaririCode\Parser\AST\Decl\InterfaceNode;
use KaririCode\Parser\AST\Decl\NamespaceNode;
use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Semantic\NominalTypeIndex;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\TestCase;

final class NominalBudgetCertificationTest extends TestCase
{
    public function testDeclarationLimitAndNestedNamespaceRejection(): void
    {
        $nodes = [];
        for ($i = 0; $i < 256; ++$i) {
            $nodes[] = self::classNode('C' . $i);
        }
        $index = self::index($nodes);
        self::assertNotNull($index);
        self::assertCount(256, $index->declarations());
        self::assertNull(self::index([...$nodes, self::classNode('Overflow')]));
        $nested = new NamespaceNode('Outer', [new NamespaceNode('Inner', [], Span::zero())], Span::zero());
        self::assertNull(self::index([$nested]));
    }

    public function testDepthAndLineageBoundaries(): void
    {
        $nodes = [self::classNode('C0')];
        for ($i = 1; $i <= 64; ++$i) {
            $nodes[] = self::classNode('C' . $i, 'C' . ($i - 1));
        }
        $index = self::index($nodes);
        self::assertNotNull($index);
        self::assertTrue($index->isSubtype('C63', 'C0'));
        self::assertNull($index->isSubtype('C64', 'C0'));
        $lineage = $index->classLineage('C63');
        self::assertNotNull($lineage);
        self::assertCount(64, $lineage);
        self::assertNull($index->classLineage('C64'));
    }

    public function testWorkBudgetAtExactly1024Visits(): void
    {
        $nodes = [self::interfaceNode('Target'), self::interfaceNode('L0'), self::interfaceNode('R0')];
        for ($i = 1; $i <= 9; ++$i) {
            $parents = ['L' . ($i - 1), 'R' . ($i - 1)];
            $nodes[] = self::interfaceNode('L' . $i, $parents);
            $nodes[] = self::interfaceNode('R' . $i, $parents);
        }
        // L9 has 1023 visits in the current bounded DFS, including repeats.
        $nodes[] = self::interfaceNode('AtLimit', ['L9']);
        $nodes[] = self::interfaceNode('OverLimit', ['AtLimit']);
        $index = self::index($nodes);
        self::assertNotNull($index);
        self::assertFalse($index->isSubtype('AtLimit', 'Target'));
        self::assertNull($index->isSubtype('OverLimit', 'Target'));
    }

    /** @param list<Node> $nodes */
    private static function index(array $nodes): ?NominalTypeIndex
    {
        return NominalTypeIndex::fromBlock(new BlockNode($nodes, Span::zero()));
    }

    private static function classNode(string $name, ?string $parent = null): ClassNode
    {
        return new ClassNode($name, false, false, false, $parent === null ? null : new NameNode($parent, Span::zero()), [], [], [], Span::zero());
    }

    /** @param list<string> $parents */
    private static function interfaceNode(string $name, array $parents = []): InterfaceNode
    {
        return new InterfaceNode($name, array_map(static fn(string $parent): NameNode => new NameNode($parent, Span::zero()), $parents), [], [], Span::zero());
    }
}
