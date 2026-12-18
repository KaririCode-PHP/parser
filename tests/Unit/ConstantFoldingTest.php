<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Expr\CoalesceNode;
use KaririCode\Parser\Core\AST\Expr\TernaryNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\ConstantFolding;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What Zend's constant evaluation keeps of `?:` and `??`
 * (zend_eval_const_expr()): the side a constant decides; both where the
 * parser does not know the constant.
 */
final class ConstantFoldingTest extends TestCase
{
    /** @return array<string, array{string, ?string}> an expression; the source of the child kept, null for both */
    public static function expressions(): array
    {
        return [
            'true'                   => ['true ? $a : $b', '$a'],
            'false'                  => ['false ? $a : $b', '$b'],
            'zero'                   => ['0 ? $a : $b', '$b'],
            'unknown'                => ['$c ? $a : $b', null],
            'a constant'             => ['FOO ? $a : $b', null],
            'short, true'            => ['1 ?: $b', '1'],
            'short, false'           => ['0 ?: $b', '$b'],
            'short, unknown'         => ['$c ?: $b', null],
            'null'                   => ['null ?? $b', '$b'],
            'NULL qualified'         => ['\NULL ?? $b', '$b'],
            'false is not null'      => ['false ?? $b', 'false'],
            'zero is not null'       => ['0 ?? $b', '0'],
            'an empty array'         => ['[] ?? $b', '[]'],
            'a variable'             => ['$a ?? $b', null],
            'a relative null'        => ['namespace\null ?? $b', null],
        ];
    }

    #[DataProvider('expressions')]
    #[Test]
    public function theSideAConstantDecidesIsKept(string $expression, ?string $kept): void
    {
        $source = '<?php ' . $expression . ';';
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertSame([], $result->diagnostics->errors());
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $statement = $result->ast->statements()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);
        $node = $statement->expression();
        self::assertTrue($node instanceof TernaryNode || $node instanceof CoalesceNode);

        $children = ConstantFolding::kept($node);

        if ($kept === null) {
            self::assertNull($children);

            return;
        }

        self::assertNotNull($children);
        self::assertCount(1, $children);
        $span = $children[0]->span();
        self::assertSame($kept, substr($source, $span->startOffset, $span->endOffset - $span->startOffset));
    }
}
