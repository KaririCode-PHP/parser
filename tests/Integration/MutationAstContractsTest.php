<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Stmt;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationAstContractsTest extends TestCase
{
    #[Test]
    public function declarationChildrenPreserveAttributesAndOrder(): void
    {
        $block = self::block('
            #[A] enum E: int implements I, J { #[B] case X = 1; #[C] case Y = 2; }
            #[D] trait T { #[E] public int $x = 1; #[F] public const int N = 2; }
            interface I { #[G] public function run(#[H] int $x): int; }
        ');
        [$enum, $trait, $interface] = $block->statements();
        self::assertInstanceOf(Decl\EnumNode::class, $enum);
        self::assertNotNull($enum->scalarType());
        self::assertCount(2, $enum->implements_());
        self::assertSame([...$enum->attributeGroups(), $enum->scalarType(), ...$enum->implements_(), ...$enum->members()], $enum->children());
        foreach ($enum->members() as $case) {
            self::assertInstanceOf(Decl\EnumCaseNode::class, $case);
            self::assertNotNull($case->value());
            self::assertCount(1, $case->attributeGroups());
            self::assertSame([...$case->attributeGroups(), $case->value()], $case->children());
        }
        self::assertInstanceOf(Decl\TraitNode::class, $trait);
        self::assertSame([...$trait->attributeGroups(), ...$trait->members()], $trait->children());
        [$property, $constant] = $trait->members();
        self::assertInstanceOf(Decl\PropertyNode::class, $property);
        self::assertFalse($property->isAbstract());
        self::assertFalse($property->isFinal());
        self::assertSame([...$property->attributeGroups(), $property->type(), $property->default_()], $property->children());
        self::assertInstanceOf(Decl\ClassConstantNode::class, $constant);
        self::assertSame([...$constant->attributeGroups(), $constant->type(), $constant->value()], $constant->children());
        self::assertInstanceOf(Decl\InterfaceNode::class, $interface);
        $method = $interface->members()[0];
        self::assertInstanceOf(Decl\MethodNode::class, $method);
        self::assertNull($method->body());
        self::assertSame([...$method->attributeGroups(), ...$method->params(), $method->returnType()], $method->children());
        $parameter = $method->params()[0];
        self::assertFalse($parameter->isPromoted());
        self::assertFalse($parameter->isFinal());
        self::assertSame([...$parameter->attributeGroups(), $parameter->type()], $parameter->children());
    }

    /** @return iterable<string, array{?Visibility, ?Visibility, bool, bool, bool}> */
    public static function promotionCases(): iterable
    {
        yield 'plain' => [null, null, false, false, false];
        yield 'read visibility alone' => [Visibility::Public, null, false, false, true];
        yield 'write visibility alone' => [null, Visibility::Private, false, false, true];
        yield 'readonly alone' => [null, null, true, false, true];
        yield 'final alone' => [null, null, false, true, true];
        yield 'combined' => [Visibility::Public, Visibility::Protected, true, true, true];
    }

    #[DataProvider('promotionCases')]
    #[Test]
    public function promotionModifiersAreIndependent(?Visibility $visibility, ?Visibility $write, bool $readonly, bool $final, bool $expected): void
    {
        $param = new Decl\ParamNode(
            type: null,
            name: 'x',
            default: null,
            variadic: false,
            byRef: false,
            visibility: $visibility,
            isReadonly: $readonly,
            hooks: [],
            nodeSpan: Span::zero(),
            writeVisibility: $write,
            isFinal: $final,
        );
        self::assertSame($expected, $param->isPromoted());
        self::assertSame($final, $param->isFinal());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function hookCases(): iterable
    {
        yield 'ordinary' => ['public int $x;', false];
        yield 'virtual short get' => ['public int $x { get => 1; }', true];
        yield 'backed short set' => ['public int $x { set => $value; }', false];
        yield 'backed short get' => ['public int $x { get => $this->x; }', false];
        yield 'nested backing read' => ['public int $x { get { return 1 + $this->x; } }', false];
        yield 'different property' => ['public int $x { get => $this->y; }', true];
        yield 'different receiver' => ['public int $x { get { return $other->x; } }', true];
        yield 'nonvariable receiver' => ['public int $x { get { return getOther()->x; } }', true];
        yield 'virtual full setter' => ['public int $x { set { $this->y = $value; } }', true];
        yield 'backed full setter' => ['public int $x { set { $this->x = $value; } }', false];
    }

    #[DataProvider('hookCases')]
    #[Test]
    public function propertyBackingIsDerivedFromActualReceiverAndHook(string $source, bool $virtual): void
    {
        $class = self::block('class A { ' . $source . ' }')->statements()[0];
        self::assertInstanceOf(Decl\ClassNode::class, $class);
        $property = $class->members()[0];
        self::assertInstanceOf(Decl\PropertyNode::class, $property);
        self::assertSame($virtual, $property->isVirtual());
    }

    #[Test]
    public function abstractHookAndBodylessClosureHaveNoPhantomChildren(): void
    {
        $span = Span::zero();
        $hook = new Decl\PropertyHookNode(hookKind: PropertyHookKind::Get, isFinal: false, isAbstract: true, isShort: false, param: null, body: null, nodeSpan: $span);
        self::assertTrue(Decl\PropertyNode::hooksAreVirtual([$hook], 'x'));
        $closure = new Expr\ClosureNode(isStatic: false, returnsRef: false, params: [], uses: [], returnType: null, body: null, nodeSpan: $span);
        self::assertSame([], $closure->children());
    }

    #[Test]
    public function optionalChildrenAndDynamicMemberNamesRemainVisible(): void
    {
        $span = Span::zero();
        $a = new Expr\VariableNode('$a', $span);
        $b = new Expr\VariableNode('$b', $span);
        $c = new Expr\VariableNode('$c', $span);
        self::assertSame([$a], (new Expr\ArrayAccessNode(array: $a, index: null, nodeSpan: $span))->children());
        self::assertSame([$a, $b], (new Expr\ArrayAccessNode(array: $a, index: $b, nodeSpan: $span))->children());
        self::assertFalse((new Expr\ArrayLiteralNode([], $span))->isLongSyntax());
        self::assertSame([$a, $b], (new Expr\ListNode([null, $a, null, $b], $span))->children());
        self::assertSame([$a, $b, $c], (new Expr\MatchArmNode(conditions: [$a, $b], body: $c, nodeSpan: $span))->children());
        self::assertSame([$c], (new Expr\MatchArmNode(conditions: [], body: $c, nodeSpan: $span))->children());
        self::assertSame([$a, $b, $c], (new Expr\MethodCallNode(object: $a, method: '', arguments: [$c], nullSafe: false, nodeSpan: $span, nameExpression: $b))->children());
        self::assertSame([$a, $b, $c], (new Expr\StaticCallNode(class_: $a, method: '', arguments: [$c], nodeSpan: $span, nameExpression: $b))->children());
        self::assertSame([$a, $b], (new Stmt\SwitchCaseNode(test: null, body: [$a, $b], nodeSpan: $span))->children());
        self::assertSame([], (new Stmt\SwitchCaseNode(test: null, body: [], nodeSpan: $span))->children());
    }

    private static function block(string $source): Stmt\BlockNode
    {
        $result = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($result->hasErrors(), $source);
        self::assertInstanceOf(Stmt\BlockNode::class, $result->ast);

        return $result->ast;
    }
}
