<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Expr\ArrowFunctionNode;
use KaririCode\Parser\Core\AST\Expr\ClosureNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Contract\NodeVisitor;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\NodeTraverser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CallableChildrenTest extends TestCase
{
    #[Test]
    public function closureChildrenIncludeReturnTypeInSourceOrder(): void
    {
        $node = self::expression('(function (int $a, string $b) use ($x, &$y): int { return $a; });');
        self::assertInstanceOf(ClosureNode::class, $node);
        self::assertCount(2, $node->params());
        self::assertCount(2, $node->uses());
        self::assertNotNull($node->returnType());
        self::assertNotNull($node->body());
        self::assertSame([...$node->params(), ...$node->uses(), $node->returnType(), $node->body()], $node->children());
    }

    #[Test]
    public function arrowChildrenIncludeReturnTypeInSourceOrder(): void
    {
        $node = self::expression('(fn(int $a, string $b): int => $a);');
        self::assertInstanceOf(ArrowFunctionNode::class, $node);
        self::assertCount(2, $node->params());
        self::assertNotNull($node->returnType());
        self::assertSame([...$node->params(), $node->returnType(), $node->body()], $node->children());
    }

    #[Test]
    public function optionalReturnTypeIsNotANullChild(): void
    {
        $closure = self::expression('(function () {});');
        self::assertInstanceOf(ClosureNode::class, $closure);
        self::assertNull($closure->returnType());
        self::assertSame([$closure->body()], $closure->children());

        $arrow = self::expression('(fn() => 1);');
        self::assertInstanceOf(ArrowFunctionNode::class, $arrow);
        self::assertNull($arrow->returnType());
        self::assertSame([$arrow->body()], $arrow->children());
    }

    #[Test]
    public function visitorReplacesBothCallableReturnTypesWithoutChangingInput(): void
    {
        $visitor = new class implements NodeVisitor {
            #[\Override]
            public function enterNode(Node $node): ?Node
            {
                return $node instanceof TypeNode ? $node->withAttribute('visited', true) : null;
            }

            #[\Override]
            public function leaveNode(Node $node): ?Node
            {
                return null;
            }
        };

        foreach (['(function (): int { return 1; });', '(fn(): int => 1);'] as $source) {
            $original = self::expression($source);
            self::assertTrue($original instanceof ClosureNode || $original instanceof ArrowFunctionNode);
            $changed = (new NodeTraverser())->addVisitor($visitor)->traverse($original);
            self::assertTrue($changed instanceof ClosureNode || $changed instanceof ArrowFunctionNode);
            $originalType = $original->returnType();
            $changedType = $changed->returnType();
            self::assertNotNull($originalType);
            self::assertNotNull($changedType);
            self::assertNotSame($original, $changed);
            self::assertNotSame($originalType, $changedType);
            self::assertNull($originalType->attribute('visited'));
            self::assertTrue($changedType->attribute('visited'));
            self::assertSame($original->body(), $changed->body());
        }
    }

    private static function expression(string $source): Node
    {
        $result = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($result->hasErrors(), $source);
        self::assertNotNull($result->ast);
        $stmt = $result->ast->children()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $stmt);

        return $stmt->expression();
    }
}
