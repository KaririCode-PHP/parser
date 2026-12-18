<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\AttributeGroupNode;
use KaririCode\Parser\Core\AST\Decl\AttributeNode;
use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\EnumNode;
use KaririCode\Parser\Core\AST\Decl\InterfaceNode;
use KaririCode\Parser\Core\AST\Decl\TraitNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\CatchNode;
use KaririCode\Parser\Core\AST\Stmt\ConstNode;
use KaririCode\Parser\Core\AST\Stmt\FinallyNode;
use KaririCode\Parser\Core\AST\Stmt\NopNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DeclarationAstIntegrityTest extends TestCase
{
    #[Test]
    public function classLikeChildrenPreserveAllOrderedComponents(): void
    {
        $span = Span::zero();
        $group = new AttributeGroupNode([new AttributeNode('A', [], $span)], $span);
        $parent = new NameNode('Base', $span);
        $i = new NameNode('I', $span);
        $j = new NameNode('J', $span);
        $m = new NopNode($span);
        $n = new NopNode($span);
        $class = new ClassNode('C', false, false, false, $parent, [$i, $j], [$m, $n], [$group], $span);
        self::assertSame([$group, $parent, $i, $j, $m, $n], $class->children());
        self::assertSame([], (new ClassNode('', false, false, false, null, [], [], [], $span))->children());
        $interface = new InterfaceNode('K', [$i, $j], [$m, $n], [$group], $span);
        self::assertSame([$group, $i, $j, $m, $n], $interface->children());
        $enum = new EnumNode('E', $parent, [$i, $j], [$m, $n], [$group], $span);
        self::assertSame([$group, $parent, $i, $j, $m, $n], $enum->children());
        self::assertSame([], (new EnumNode('Empty', null, [], [], [], $span))->children());
        $trait = new TraitNode('T', [$m, $n], [$group], $span);
        self::assertSame([$group, $m, $n], $trait->children());
    }

    #[Test]
    public function constantAndExceptionChildrenPreserveValuesAndOrdering(): void
    {
        $span = Span::zero();
        $a = new NameNode('A', $span);
        $b = new NameNode('B', $span);
        $constants = new ConstNode(['UPPER' => $a, 'lower' => $b], $span);
        self::assertSame([$a, $b], $constants->children());
        self::assertSame(['UPPER' => $a, 'lower' => $b], $constants->constants());
        $body = new BlockNode([], $span);
        $catch = new CatchNode([$a, $b], '$e', $body, $span);
        self::assertSame([$a, $b, $body], $catch->children());
        self::assertSame([$a, $body], (new CatchNode([$a], null, $body, $span))->children());
        self::assertSame([$body], (new FinallyNode($body, $span))->children());
    }

    #[Test]
    public function constructCorpusNodesHaveValidSourceBoundsAndImmutableAnnotations(): void
    {
        $source = file_get_contents(__DIR__ . '/../Fixture/constructs.php');
        self::assertIsString($source);
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors());
        self::assertInstanceOf(Node::class, $result->ast);
        $pending = [$result->ast];
        $seen = [];
        while (($node = array_pop($pending)) !== null) {
            $id = spl_object_id($node);
            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $span = $node->span();
            self::assertGreaterThanOrEqual(0, $span->start->offset);
            self::assertGreaterThanOrEqual($span->start->offset, $span->end->offset);
            self::assertLessThanOrEqual(strlen($source), $span->end->offset);
            $children = $node->children();
            $copy = $node->withAttribute('integrityProbe', true);
            self::assertNotSame($node, $copy);
            self::assertNull($node->attribute('integrityProbe'));
            self::assertSame($span, $copy->span());
            self::assertSame($node->kind(), $copy->kind());
            self::assertSame($children, $copy->children());
            foreach ($children as $child) {
                $pending[] = $child;
            }
        }

        self::assertGreaterThan(100, count($seen));
    }
}
