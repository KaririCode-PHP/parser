<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\BinaryNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PhpParser\NodeDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class Php85PipeTest extends TestCase
{
    /** @return list<array{string}> */
    public static function validPipes(): array
    {
        return [
            ['$a |> trim(...) |> strtolower(...)'],
            ['$a . $b |> strlen(...)'],
            ['$a |> $f == $b'],
            ['$a + $b |> $f ?? $fallback'],
            ['$a |> (fn($x) => $x + 1) |> $f'],
            ['$a |> ($flag ? $f : $g)'],
            ['$a |> ($f ?? $g)'],
            ['$a |> $obj->transform(...)'],
            ['$a |> Foo::transform(...)'],
            ['$a |> $f | $b'],
            ['$a |> function ($x) { return $x; }'],
            ['$a |> (static fn($x) => $x)'],
        ];
    }

    #[DataProvider('validPipes')]
    #[Test]
    public function pipeRoundTripMatchesOracle(string $expression): void
    {
        $source = '<?php ' . $expression . ';';
        $parser = new PhpParser();
        $result = $parser->parse($source);
        self::assertFalse($result->hasErrors(), $source);
        self::assertNotNull($result->ast);
        $printer = new PrettyPrinter(strict: true);
        $oracle = (new ParserFactory())->createForNewestSupportedVersion();
        $dumper = new NodeDumper(['dumpComments' => false, 'dumpPositions' => false]);

        self::assertSame(
            $dumper->dump($oracle->parse($source) ?? []),
            $dumper->dump($oracle->parse($printer->printFile($result->ast)) ?? []),
            $source,
        );
    }

    #[Test]
    public function pipeChainAssociatesToTheLeft(): void
    {
        $result = (new PhpParser())->parse('<?php $a |> $f |> $g;');
        self::assertFalse($result->hasErrors());
        self::assertNotNull($result->ast);
        $stmt = $result->ast->children()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $stmt);
        $outer = $stmt->expression();
        self::assertInstanceOf(BinaryNode::class, $outer);
        self::assertSame(TokenKind::PipeForward, $outer->operator());
        self::assertInstanceOf(BinaryNode::class, $outer->left());
        self::assertSame(TokenKind::PipeForward, $outer->left()->operator());
    }

    #[Test]
    public function unparenthesizedArrowFunctionIsRejectedAndParserCanBeReused(): void
    {
        $parser = new PhpParser();
        $result = $parser->parse('<?php $a |> fn($x) => $x;');
        self::assertTrue($result->hasErrors());
        self::assertStringContainsString('parenthesized', $result->diagnostics->errors()[0]->message);
        self::assertFalse($parser->parse('<?php $a |> (fn($x) => $x);')->hasErrors());
    }
}
