<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\MatchNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AstStructuralIntegrityTest extends TestCase
{
    #[Test]
    public function matchChildrenAndSpansPreserveSourceOrder(): void
    {
        $source = '<?php $out = match ($x) { 1, 2 => f(value: [3, 4]), default => 0 };';
        $root = self::parse($source);
        self::assertCount(1, $root->children());
        $statement = $root->children()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);
        $assignment = $statement->expression();
        self::assertInstanceOf(AssignNode::class, $assignment);
        $match = $assignment->value();
        self::assertInstanceOf(MatchNode::class, $match);
        self::assertSame([$assignment->target(), $match], $assignment->children());
        self::assertCount(2, $match->arms());
        self::assertSame([$match->subject(), ...$match->arms()], $match->children());
        $first = $match->arms()[0];
        $default = $match->arms()[1];
        self::assertCount(2, $first->conditions());
        self::assertSame([...$first->conditions(), $first->body()], $first->children());
        self::assertSame([$default->body()], $default->children());
        self::assertTrue($default->isDefault());
        self::assertSame(NodeKind::FunctionCall, $first->body()->kind());
        self::assertSame('match ($x) { 1, 2 => f(value: [3, 4]), default => 0 }', self::slice($source, $match));

        $nodes = [$root];
        $seen = [];
        while (($node = array_pop($nodes)) !== null) {
            $identity = spl_object_id($node);
            self::assertArrayNotHasKey($identity, $seen, 'Repeated node in this tree');
            $seen[$identity] = true;
            $span = $node->span();
            self::assertGreaterThanOrEqual(0, $span->start->offset);
            self::assertGreaterThanOrEqual($span->start->offset, $span->end->offset);
            self::assertLessThanOrEqual(strlen($source), $span->end->offset);
            $last = $span->start->offset;
            foreach ($node->children() as $child) {
                self::assertGreaterThanOrEqual($last, $child->span()->start->offset);
                self::assertLessThanOrEqual($span->end->offset, $child->span()->end->offset);
                $last = $child->span()->start->offset;
                $nodes[] = $child;
            }
        }

        self::assertGreaterThan(10, count($seen));
    }

    #[Test]
    public function annotationDoesNotMutateOrReplaceStructuralChildren(): void
    {
        $root = self::parse('<?php $x = f(1, 2);');
        $annotated = $root->withAttribute('analysis', 'verified');
        self::assertNotSame($root, $annotated);
        self::assertNull($root->attribute('analysis'));
        self::assertSame('verified', $annotated->attribute('analysis'));
        self::assertSame($root->children(), $annotated->children());
        self::assertSame($root->span(), $annotated->span());
        self::assertSame($root->kind(), $annotated->kind());
    }

    private static function parse(string $source): BlockNode
    {
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors());
        self::assertInstanceOf(BlockNode::class, $result->ast);

        return $result->ast;
    }

    private static function slice(string $source, Node $node): string
    {
        $span = $node->span();

        return substr($source, $span->start->offset, $span->end->offset - $span->start->offset);
    }
}
