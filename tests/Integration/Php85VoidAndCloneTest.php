<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\CastNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\UnaryNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PhpParser\NodeDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class Php85VoidAndCloneTest extends TestCase
{
    /** @return list<array{string}> */
    public static function validSources(): array
    {
        return [
            ['(void) f();'],
            ['(void) $a + $b;'],
            ['(VOID) $a = f();'],
            ['for ((void) init(); ready(); (void) step()) {}'],
            ['for ($a = 0, (void) init(); (void) f(), ready(); ++$a, (void) step()) {}'],
            ['clone $a;'],
            ['clone($a);'],
            ['clone($a)->property;'],
            ['(clone $a)->property;'],
            ['clone($a, ["name" => "new"]);'],
            ['clone($a,);'],
            ['clone(object: $a, withProperties: ["name" => "new"]);'],
            ['clone(...$args);'],
            ['clone(...);'],
            ['clone();'],
        ];
    }

    #[DataProvider('validSources')]
    #[Test]
    public function validSyntaxRoundTripsAgainstOracle(string $body): void
    {
        $source = '<?php ' . $body;
        $result = (new PhpParser())->parse($source);
        self::assertFalse($result->hasErrors(), $source);
        self::assertNotNull($result->ast);

        $oracle = (new ParserFactory())->createForNewestSupportedVersion();
        $dumper = new NodeDumper(['dumpComments' => false, 'dumpPositions' => false]);
        $printed = (new PrettyPrinter(strict: true))->printFile($result->ast);

        self::assertSame(
            $dumper->dump($oracle->parse($source) ?? []),
            $dumper->dump($oracle->parse($printed) ?? []),
            $source,
        );
    }

    /** @return list<array{string}> */
    public static function invalidVoidContexts(): array
    {
        return [
            ['$x = (void) f();'],
            ['return (void) f();'],
            ['echo (void) f();'],
            ['if ((void) f()) {}'],
            ['g((void) f());'],
            ['[(void) f()];'],
            ['unset((void) f());'],
        ];
    }

    #[DataProvider('invalidVoidContexts')]
    #[Test]
    public function voidCastIsNotAnOrdinaryExpression(string $body): void
    {
        $parser = new PhpParser();
        self::assertTrue($parser->parse('<?php ' . $body)->hasErrors(), $body);
        self::assertFalse($parser->parse('<?php (void) f();')->hasErrors());
    }

    #[Test]
    public function astDistinguishesVoidAndCloneForms(): void
    {
        $result = (new PhpParser())->parse('<?php (void) f(); clone($a); clone($a, []); clone($a,);');
        self::assertFalse($result->hasErrors());
        self::assertNotNull($result->ast);
        $statements = $result->ast->children();
        self::assertCount(4, $statements);
        self::assertInstanceOf(ExpressionStmtNode::class, $statements[0]);
        self::assertInstanceOf(ExpressionStmtNode::class, $statements[1]);
        self::assertInstanceOf(ExpressionStmtNode::class, $statements[2]);
        self::assertInstanceOf(ExpressionStmtNode::class, $statements[3]);
        $cast = $statements[0]->expression();
        self::assertInstanceOf(CastNode::class, $cast);
        self::assertSame(TokenKind::CastVoid, $cast->castKind());
        self::assertInstanceOf(UnaryNode::class, $statements[1]->expression());
        $call = $statements[2]->expression();
        self::assertInstanceOf(FunctionCallNode::class, $call);
        self::assertCount(2, $call->arguments());
        $trailing = $statements[3]->expression();
        self::assertInstanceOf(FunctionCallNode::class, $trailing);
        self::assertTrue($trailing->attribute('trailingComma'));
    }
}
