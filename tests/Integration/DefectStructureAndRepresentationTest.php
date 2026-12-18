<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Expr\ArrayItemNode;
use KaririCode\Parser\Core\AST\Expr\ArrayLiteralNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\YieldNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\BreakNode;
use KaririCode\Parser\Core\AST\Stmt\ContinueNode;
use KaririCode\Parser\Core\AST\Stmt\IfNode;
use KaririCode\Parser\Core\AST\Stmt\ReturnNode;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DefectStructureAndRepresentationTest extends TestCase
{
    #[Test]
    public function optionalStatementChildrenAndExactPrinting(): void
    {
        $span = Span::zero();
        $value = new LiteralNode(TokenKind::LiteralInteger, '2', $span);
        $printer = new PrettyPrinter(strict: true);
        foreach ([
            [new BreakNode($value, $span), new BreakNode(null, $span), 'break'],
            [new ContinueNode($value, $span), new ContinueNode(null, $span), 'continue'],
            [new ReturnNode($value, $span), new ReturnNode(null, $span), 'return'],
        ] as [$full, $empty, $keyword]) {
            self::assertSame([$value], $full->children());
            self::assertSame([], $empty->children());
            self::assertSame($keyword . " 2;\n", $printer->print($full));
            self::assertSame($keyword . ";\n", $printer->print($empty));
        }
    }

    #[Test]
    public function yieldAndArrayChildrenPreserveOrderAndOmissions(): void
    {
        $span = Span::zero();
        $key = new LiteralNode(TokenKind::LiteralInteger, '1', $span);
        $value = new LiteralNode(TokenKind::LiteralInteger, '2', $span);
        $yield = new YieldNode($key, $value, false, $span);
        self::assertSame(NodeKind::Yield_, $yield->kind());
        self::assertSame([$key, $value], $yield->children());
        $from = new YieldNode(null, $value, true, $span);
        self::assertSame(NodeKind::YieldFrom, $from->kind());
        self::assertSame([$value], $from->children());
        self::assertSame([], (new YieldNode(null, null, false, $span))->children());

        $first = new ArrayItemNode($key, $value, false, $span);
        $second = new ArrayItemNode(null, $key, false, $span);
        $array = new ArrayLiteralNode([$first, null, $second], $span);
        self::assertSame([$first, $second], $array->children());
        self::assertSame([$first, null, $second], $array->items());
        self::assertSame([$key, $value], $first->children());
        self::assertSame([$key], $second->children());
    }

    #[Test]
    public function nullableAndParenthesizedTypeRepresentation(): void
    {
        $span = Span::zero();
        $plain = new TypeNode('string', false, false, false, [], $span);
        $nullable = new TypeNode('string', true, false, false, [], $span);
        $printer = new PrettyPrinter(strict: true);
        self::assertSame(NodeKind::NullableType, $nullable->kind());
        self::assertSame('string', $printer->print($plain));
        self::assertSame('?string', $printer->print($nullable));
        self::assertSame('(string)', $printer->print($plain->withAttribute('parenthesized', true)));
    }

    #[Test]
    public function dnfSignaturePrintsIntersectionParenthesesExactlyOnce(): void
    {
        $source = '<?php function f((A&B)|C $x): (A&B)|C { return $x; }';
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false);
        $result = $parser->parse($source, $config);
        self::assertFalse($result->hasErrors());
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $printer = new PrettyPrinter(strict: true);
        $output = $printer->printFile($result->ast);
        self::assertStringContainsString('(A&B)|C $x', $output);
        self::assertStringContainsString(': (A&B)|C', $output);
        self::assertStringNotContainsString('((A&B))', $output);
        try {
            self::assertNotEmpty(token_get_all($output, TOKEN_PARSE));
        } catch (\ParseError $error) {
            self::fail('PrettyPrinter produced invalid PHP: ' . $error->getMessage());
        }
        $again = $parser->parse($output, $config);
        self::assertFalse($again->hasErrors());
        self::assertInstanceOf(BlockNode::class, $again->ast);
        self::assertSame($output, $printer->printFile($again->ast));
    }

    #[Test]
    public function alternativeSyntaxRetainsEveryElseifAndBranch(): void
    {
        $source = '<?php if ($a): echo 1; elseif ($b): echo 2; elseif ($c): echo 3; else: echo 4; endif;';
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false);
        $result = $parser->parse($source, $config);
        self::assertFalse($result->hasErrors());
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $statement = $result->ast->children()[0];
        self::assertInstanceOf(IfNode::class, $statement);
        self::assertCount(2, $statement->elseIfClauses());
        self::assertNotNull($otherwise = $statement->elseBranch());
        self::assertSame([$statement->condition(), $statement->thenBranch(), ...$statement->elseIfClauses(), $otherwise], $statement->children());
        self::assertTrue($statement->thenBranch()->attribute('alternativeSyntax'));
        foreach ($statement->elseIfClauses() as $clause) {
            self::assertInstanceOf(IfNode::class, $clause);
            self::assertTrue($clause->thenBranch()->attribute('alternativeSyntax'));
            self::assertCount(1, $clause->thenBranch()->children());
        }

        $printed = (new PrettyPrinter(strict: true))->printFile($result->ast);
        $again = $parser->parse($printed, $config);
        self::assertFalse($again->hasErrors());
        self::assertInstanceOf(BlockNode::class, $again->ast);
        self::assertSame($printed, (new PrettyPrinter(strict: true))->printFile($again->ast));
    }
}
