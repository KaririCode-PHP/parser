<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\ErrorNode;
use KaririCode\Parser\Core\AST\Expr\ArrayLiteralNode;
use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\PartialApplicationNode;
use KaririCode\Parser\Core\AST\Expr\YieldNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ExpressionParser where its bookkeeping shows: the placeholder count that
 * tells a call from a partial application when a first-class callable or
 * a rest placeholder sits next to a `?`, on the indexed and the streamed
 * route; a variable variable nested past the limit; the dereference of an
 * attributed true, false or null; and the spans of a spread or a yielded
 * value in parentheses.
 */
final class MutationExpressionParserEdgesTest extends TestCase
{
    /** @return array<string, array{string, bool}> source; whether it is parsed on the streamed route */
    public static function partialApplications(): array
    {
        $cases = [];

        foreach (['a first-class callable after a placeholder' => '$g = g(?, f(...));', 'a first-class callable before a placeholder' => '$g = g(f(...), ?);', 'a rest placeholder after a placeholder' => '$g = f(?, ...);'] as $name => $source) {
            $cases[$name . ', indexed'] = [$source, false];
            $cases[$name . ', streamed'] = [$source, true];
        }

        return $cases;
    }

    #[DataProvider('partialApplications')]
    #[Test]
    public function aCallWithAPlaceholderBesideAnotherIsAPartialApplication(string $source, bool $streamed): void
    {
        $result = (new PhpParser())->parse('<?php ' . $source, new ParseConfig(bind: false, typeCheck: false, limits: $streamed ? new ResourceLimits() : null));
        self::assertSame([], $result->diagnostics->errors());

        $assign = self::expression($result->ast);
        self::assertInstanceOf(AssignNode::class, $assign);
        self::assertInstanceOf(PartialApplicationNode::class, $assign->value());
    }

    #[Test]
    public function aVariableVariableNestedPastTheLimitIsTheError(): void
    {
        // Each `$` is a level: the 1,025th abandons the source, and no level wraps what it abandoned.
        $result = (new PhpParser())->parse('<?php ' . \str_repeat('$', 1025) . 'x;', new ParseConfig(bind: false, typeCheck: false));

        self::assertSame(['Nesting deeper than 1024 levels; the rest of the source is skipped'], \array_map(static fn($d): string => $d->message, $result->diagnostics->errors()));
        self::assertInstanceOf(ErrorNode::class, self::expression($result->ast));
    }

    #[Test]
    public function anAttributedTrueFalseOrNullTakesTheDereferenceOfAName(): void
    {
        // Zend reads true, false and null as names, which a call or `::` takes:
        // the attributes on the operand are the one diagnostic, not even a
        // cascade follows them, as Zend reports one error.
        foreach (['$y = #[A] true();' => 'true', '$y = #[A] false::C;' => 'false', '$y = #[A] null();' => 'null'] as $statement => $name) {
            $diagnostics = (new PhpParser())->parse('<?php ' . $statement, new ParseConfig(bind: false, typeCheck: false))->diagnostics->all();

            self::assertSame(["Expected 'function' or 'fn' after attributes, got '{$name}'"], \array_map(static fn($d): string => $d->message, $diagnostics), $statement);
        }
    }

    #[Test]
    public function aSpreadInParenthesesSpansThem(): void
    {
        $assign = self::expression((new PhpParser())->parse('<?php $a = [...($b)];', new ParseConfig(bind: false, typeCheck: false))->ast);
        self::assertInstanceOf(AssignNode::class, $assign);
        $array = $assign->value();
        self::assertInstanceOf(ArrayLiteralNode::class, $array);
        $item = $array->items()[0];
        self::assertNotNull($item);

        self::assertSame([12, 19], self::offsets($item->span()), '`...($b)`');
    }

    #[Test]
    public function aYieldedValueInParenthesesSpansThem(): void
    {
        foreach (['yield ($a);' => [21, 31], 'yield 1 => ($a);' => [21, 36]] as $statement => $offsets) {
            $function = (new PhpParser())->parse('<?php function g() { ' . $statement . ' }', new ParseConfig(bind: false, typeCheck: false))->ast;
            self::assertInstanceOf(BlockNode::class, $function);
            $declaration = $function->statements()[0];
            self::assertInstanceOf(FunctionNode::class, $declaration);
            $body = $declaration->body();
            self::assertInstanceOf(BlockNode::class, $body);
            $yield = self::expression($body);
            self::assertInstanceOf(YieldNode::class, $yield);

            self::assertSame($offsets, self::offsets($yield->span()), $statement);
        }
    }

    private static function expression(?Node $block): Node
    {
        self::assertInstanceOf(BlockNode::class, $block);
        $statement = $block->statements()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);

        return $statement->expression();
    }

    /** @return array{int, int} */
    private static function offsets(Span $span): array
    {
        return [$span->start->offset, $span->end->offset];
    }
}
