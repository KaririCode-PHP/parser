<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Stmt\DeclareNode;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AstBoundaryCertificationTest extends TestCase
{
    #[Test]
    public function functionWithoutBodyDoesNotInventChild(): void
    {
        $span = Span::zero();
        $type = new NameNode('int', $span);
        $declaration = new FunctionNode('f', [], $type, null, false, [], $span);
        self::assertSame([$type], $declaration->children());
        self::assertSame([], (new FunctionNode('g', [], null, null, false, [], $span))->children());
    }

    #[Test]
    public function propertyDefaultsAreNeitherAbstractNorFinal(): void
    {
        $property = new PropertyNode(Visibility::Public, null, false, false, null, 'x', null, [], [], Span::zero());
        self::assertFalse($property->isAbstract());
        self::assertFalse($property->isFinal());
    }

    #[Test]
    public function declareDefaultIsBodyless(): void
    {
        $span = Span::zero();
        $directive = new NameNode('strict_types', $span);
        $declare = new DeclareNode(['strict_types' => $directive], [], $span);
        self::assertFalse($declare->hasBody());
        self::assertSame([$directive], $declare->children());
        self::assertTrue((new DeclareNode(['strict_types' => $directive], [], $span, true))->hasBody());
    }
}
