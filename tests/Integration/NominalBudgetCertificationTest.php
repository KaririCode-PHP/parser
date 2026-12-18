<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\InterfaceNode;
use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Semantic\NominalDeclaration;
use KaririCode\Parser\Core\Semantic\NominalNameContext;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NominalBudgetCertificationTest extends TestCase
{
    #[Test]
    public function declarationLimitAndNestedNamespaceRejection(): void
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

    #[Test]
    public function depthAndLineageBoundaries(): void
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

    #[Test]
    public function workBudgetAtExactly1024Visits(): void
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

    #[Test]
    public function importCapacityAndQualifiedResolution(): void
    {
        $context = new NominalNameContext('Local');
        self::assertNull($context->withImport(new UseNode('', 'Alias', 'class', Span::zero())));
        self::assertNull($context->withImport(new UseNode('Vendor\\Base', '', 'class', Span::zero())));
        $imported = $context->withImport(new UseNode('Vendor\\Base', 'Alias', 'class', Span::zero()));
        self::assertNotNull($imported);
        self::assertNull($imported->withImport(new UseNode('Other', 'ALIAS', 'class', Span::zero())));
        self::assertSame('vendor\\base\\nested\\leaf', $imported->resolve('ALIAS\\Nested\\Leaf'));
        self::assertSame('local\\nested\\leaf', $imported->resolve('NAMESPACE\\Nested\\Leaf'));
        for ($i = 0; $i < 256; ++$i) {
            $next = $context->withImport(new UseNode('Vendor\\C' . $i, 'C' . $i, 'class', Span::zero()));
            self::assertNotNull($next);
            $context = $next;
        }
        self::assertSame('vendor\\c255', $context->resolve('C255'));
        self::assertNull($context->withImport(new UseNode('Extra', 'Extra', 'class', Span::zero())));
    }

    #[Test]
    public function parentCountBoundary(): void
    {
        $context = new NominalNameContext();
        $parents = [];
        for ($i = 0; $i < 64; ++$i) {
            $parents[] = 'P' . $i;
        }
        $accepted = new NominalDeclaration('accepted', self::interfaceNode('Accepted', $parents), $context);
        self::assertSame(array_map(strtolower(...), $parents), $accepted->parents());
        $rejected = new NominalDeclaration('rejected', self::interfaceNode('Rejected', [...$parents, 'Overflow']), $context);
        self::assertNull($rejected->parents());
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
