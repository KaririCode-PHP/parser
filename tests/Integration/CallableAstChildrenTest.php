<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\AttributeGroupNode;
use KaririCode\Parser\Core\AST\Decl\AttributeNode;
use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Decl\PropertyHookNode;
use KaririCode\Parser\Core\AST\Expr\ArrowFunctionNode;
use KaririCode\Parser\Core\AST\Expr\ClosureNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CallableAstChildrenTest extends TestCase
{
    #[Test]
    public function callableSyntaxGroupsFilterAnnotationsAndPreserveChildIdentity(): void
    {
        $span = Span::zero();
        $first = new AttributeGroupNode([new AttributeNode('A', [], $span)], $span);
        $second = new AttributeGroupNode([new AttributeNode('B', [], $span)], $span);
        $body = new VariableNode('$x', $span);
        $param = new ParamNode(null, 'x', null, false, false, null, false, [], $span);
        $arrow = new ArrowFunctionNode(false, false, [$param], null, $body, $span);
        self::assertSame([$param, $body], $arrow->children());
        $annotated = $arrow->withAttribute('attributeGroups', [$first, 'metadata', $body, null, $second]);
        self::assertSame([$first, $second], $annotated->syntaxAttributeGroups());
        self::assertSame([$first, $second, $param, $body], $annotated->children());
        self::assertSame([$param, $body], $arrow->children());
        self::assertSame([], $arrow->withAttribute('attributeGroups', false)->syntaxAttributeGroups());
    }

    #[Test]
    public function closureOptionalChildrenAndCaptureOrder(): void
    {
        $span = Span::zero();
        $param = new ParamNode(null, 'p', null, false, false, null, false, [], $span);
        $a = new VariableNode('$a', $span);
        $b = new VariableNode('$b', $span);
        $returnType = new \KaririCode\Parser\Core\AST\Decl\TypeNode('int', false, false, false, [], $span);
        $body = new BlockNode([], $span);
        $group = new AttributeGroupNode([new AttributeNode('A', [], $span)], $span);
        $closure = (new ClosureNode(true, false, [$param], [$a, $b], $returnType, $body, $span))->withAttribute('attributeGroups', [$group]);
        self::assertSame([$group, $param, $a, $b, $returnType, $body], $closure->children());
        self::assertSame([$a, $b], $closure->uses());
        $empty = new ClosureNode(false, false, [], [], null, null, $span);
        self::assertSame([], $empty->children());
        $arrow = new ArrowFunctionNode(true, false, [$param], $returnType, $a, $span);
        self::assertSame([$param, $returnType, $a], $arrow->children());
    }

    #[Test]
    public function propertyHookChildrenIncludeOnlyPresentSyntax(): void
    {
        $span = Span::zero();
        $param = new ParamNode(null, 'value', null, false, false, null, false, [], $span);
        $body = new VariableNode('$value', $span);
        $group = new AttributeGroupNode([new AttributeNode('A', [], $span)], $span);
        $hook = (new PropertyHookNode(PropertyHookKind::Set, false, false, true, $param, $body, $span))->withAttribute('attributeGroups', [$group]);
        self::assertSame([$group, $param, $body], $hook->children());
        $abstract = new PropertyHookNode(PropertyHookKind::Get, false, true, false, null, null, $span);
        self::assertSame([], $abstract->children());
    }
}
