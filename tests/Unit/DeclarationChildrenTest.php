<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Decl\InterfaceNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DeclarationChildrenTest extends TestCase
{
    #[Test]
    public function functionChildrenPreserveEveryDeclaredChildInOrder(): void
    {
        $root = self::parse('<?php #[A] #[B] function f(int $x, string $y): int { return $x; }');
        $function = $root->children()[0];
        self::assertInstanceOf(FunctionNode::class, $function);
        self::assertCount(2, $function->attributeGroups());
        self::assertCount(2, $function->params());
        self::assertNotNull($function->returnType());
        self::assertNotNull($function->body());
        self::assertSame(
            [...$function->attributeGroups(), ...$function->params(), $function->returnType(), $function->body()],
            $function->children(),
        );
    }

    #[Test]
    public function interfaceChildrenIncludeAttributesParentsAndMembers(): void
    {
        $root = self::parse('<?php #[A] #[B] interface I extends J, K { public function f(): int; public function g(): string; }');
        $interface = $root->children()[0];
        self::assertInstanceOf(InterfaceNode::class, $interface);
        self::assertCount(2, $interface->attributeGroups());
        self::assertCount(2, $interface->extends_());
        self::assertCount(2, $interface->members());
        self::assertSame(
            [...$interface->attributeGroups(), ...$interface->extends_(), ...$interface->members()],
            $interface->children(),
        );
    }

    #[Test]
    public function concreteAndAbstractMethodsExposeTheirChildren(): void
    {
        $root = self::parse('<?php abstract class C { #[A] #[B] public function f(int $x, string $y): int { return $x; } #[A] abstract public function g(int $x): int; }');
        $methods = [];
        foreach ($root->children()[0]->children() as $child) {
            if ($child instanceof MethodNode) {
                $methods[] = $child;
            }
        }
        self::assertCount(2, $methods);
        [$concrete, $abstract] = $methods;
        self::assertCount(2, $concrete->attributeGroups());
        self::assertCount(2, $concrete->params());
        self::assertNotNull($concrete->returnType());
        self::assertNotNull($concrete->body());
        self::assertSame(
            [...$concrete->attributeGroups(), ...$concrete->params(), $concrete->returnType(), $concrete->body()],
            $concrete->children(),
        );
        self::assertCount(1, $abstract->attributeGroups());
        self::assertCount(1, $abstract->params());
        self::assertNotNull($abstract->returnType());
        self::assertNull($abstract->body());
        self::assertSame(
            [...$abstract->attributeGroups(), ...$abstract->params(), $abstract->returnType()],
            $abstract->children(),
        );
    }

    #[Test]
    public function optionalChildrenAreAbsentRatherThanNullEntries(): void
    {
        $root = self::parse('<?php function f() {} interface I { public function g(); }');
        $function = $root->children()[0];
        $interface = $root->children()[1];
        self::assertInstanceOf(FunctionNode::class, $function);
        self::assertInstanceOf(InterfaceNode::class, $interface);
        self::assertNull($function->returnType());
        self::assertSame([$function->body()], $function->children());
        $method = $interface->members()[0];
        self::assertInstanceOf(MethodNode::class, $method);
        self::assertNull($method->returnType());
        self::assertNull($method->body());
        self::assertSame([], $method->children());
    }

    private static function parse(string $source): Node
    {
        $result = (new PhpParser())->parse($source);
        self::assertFalse($result->hasErrors());
        self::assertInstanceOf(Node::class, $result->ast);

        return $result->ast;
    }
}
