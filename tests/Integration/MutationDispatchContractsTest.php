<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Expr\BinaryNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\CallGraphBuilder;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\PredicateRefiner;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationDispatchContractsTest extends TestCase
{
    /** @return iterable<string, array{string, NodeKind}> */
    public static function callSites(): iterable
    {
        yield 'nullsafe' => ['$obj?->f();', NodeKind::NullsafeMethodCall];
        yield 'eval' => ['eval($code);', NodeKind::Eval_];
        yield 'include' => ['include $file;', NodeKind::Include_];
        yield 'closure' => ['$f = function () { \hidden(); };', NodeKind::Closure];
        yield 'arrow' => ['$f = fn () => \hidden();', NodeKind::ArrowFunction];
        yield 'function' => ['function nested() { \hidden(); }', NodeKind::Function_];
        yield 'class' => ['class Nested { function run() { \hidden(); } }', NodeKind::Class_];
        yield 'interface' => ['interface Nested { function run(); }', NodeKind::Interface_];
        yield 'trait' => ['trait Nested { function run() { \hidden(); } }', NodeKind::Trait_];
        yield 'enum' => ['enum Nested { case X; }', NodeKind::Enum_];
    }

    #[DataProvider('callSites')]
    #[Test]
    public function unresolvedSitesAreRecordedWithoutTraversingNestedScopes(string $source, NodeKind $kind): void
    {
        $caller = self::function('function caller() {' . $source . '}');
        $graph = CallGraphBuilder::build(['caller' => $caller]);
        self::assertNotNull($graph);
        self::assertCount(1, $graph->sites['caller']);
        self::assertSame($kind, $graph->sites['caller'][0]->node->kind());
        self::assertTrue($graph->sites['caller'][0]->isUnresolved());
        self::assertTrue($graph->hasUnresolved('caller'));
        self::assertSame([], $graph->calleesOf('caller'));
    }

    /** @return iterable<string, array{TokenKind, bool}> */
    public static function logicalOperators(): iterable
    {
        yield 'symbol and' => [TokenKind::BoolAnd, true];
        yield 'keyword and' => [TokenKind::KwAnd, true];
        yield 'symbol or' => [TokenKind::BoolOr, false];
        yield 'keyword or' => [TokenKind::KwOr, false];
    }

    #[DataProvider('logicalOperators')]
    #[Test]
    public function logicalOperatorRefinesBothOperandsOnDefiniteEdge(TokenKind $kind, bool $truth): void
    {
        $span = Span::zero();
        $node = new BinaryNode($kind, new VariableNode('$x', $span), new VariableNode('$y', $span), $span);
        $bool = AbstractType::of(Kind::True_, Kind::False_);
        $input = TypeEnvironment::empty()->assign('$x', $bool)->assign('$y', $bool);
        $result = (new PredicateRefiner())->refine($node, $input, $truth);
        self::assertNotNull($result);
        self::assertFalse($result->isQuarantined());
        $expected = AbstractType::of($truth ? Kind::True_ : Kind::False_);
        self::assertTrue($result->typeOf('$x')->equivalent($expected));
        self::assertTrue($result->typeOf('$y')->equivalent($expected));
    }

    /** @return iterable<string, array{TokenKind, string, bool|null}> */
    public static function literals(): iterable
    {
        yield 'true' => [TokenKind::KwTrue, 'true', true];
        yield 'false' => [TokenKind::KwFalse, 'false', false];
        yield 'null' => [TokenKind::KwNull, 'null', false];
        yield 'integer' => [TokenKind::LiteralInteger, '1', null];
        yield 'float' => [TokenKind::LiteralFloat, '1.5', null];
        yield 'string' => [TokenKind::LiteralString, "'x'", null];
    }

    #[DataProvider('literals')]
    #[Test]
    public function literalPredicateDistinguishesImpossibleAndUnknownBranches(TokenKind $kind, string $value, ?bool $known): void
    {
        $input = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::Integer));
        $node = new LiteralNode(literalKind: $kind, value: $value, nodeSpan: Span::zero());
        $refiner = new PredicateRefiner();
        foreach ([true, false] as $truth) {
            $result = $refiner->refine($node, $input, $truth);
            if ($known !== null && $known !== $truth) {
                self::assertNull($result);
            } else {
                self::assertSame($input, $result);
            }
        }
    }

    #[Test]
    public function unsupportedComparisonQuarantinesFacts(): void
    {
        $span = Span::zero();
        $input = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::Integer));
        $literal = new LiteralNode(literalKind: TokenKind::LiteralInteger, value: '1', nodeSpan: $span);
        foreach ([TokenKind::Less, TokenKind::Identical, TokenKind::NotIdentical] as $operator) {
            $node = new BinaryNode($operator, new VariableNode('$x', $span), $literal, $span);
            $result = (new PredicateRefiner())->refine($node, $input, true);
            self::assertNotNull($result);
            self::assertTrue($result->isQuarantined());
        }
    }

    /** @return iterable<string, array{string, NodeKind, FlowEdgeKind, bool}> */
    public static function flowStatements(): iterable
    {
        yield 'bare return' => ['return;', NodeKind::Return_, FlowEdgeKind::Return_, false];
        yield 'value return' => ['return $x;', NodeKind::Return_, FlowEdgeKind::Return_, true];
        yield 'empty statement' => [';', NodeKind::Nop, FlowEdgeKind::Next, false];
        yield 'echo' => ['echo $x;', NodeKind::Echo_, FlowEdgeKind::Next, true];
    }

    #[DataProvider('flowStatements')]
    #[Test]
    public function tryBodyClassifiesNormalAndExceptionalEdges(string $source, NodeKind $kind, FlowEdgeKind $normal, bool $exceptional): void
    {
        $body = self::function('function caller() { try {' . $source . '} catch (\Throwable $e) {} }')->body();
        self::assertInstanceOf(BlockNode::class, $body);
        $graph = ControlFlowBuilder::build($body);
        self::assertNotNull($graph);
        $found = false;
        foreach ($graph->vertices as $vertex => $node) {
            if ($node?->kind() !== $kind) {
                continue;
            }

            $edges = array_column($graph->successors($vertex), 'kind');
            self::assertContains($normal, $edges);
            self::assertSame($exceptional, in_array(FlowEdgeKind::Exception, $edges, true));
            $found = true;
        }

        self::assertTrue($found);
    }

    private static function function(string $source): FunctionNode
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $node = $parsed->ast->statements()[0];
        self::assertInstanceOf(FunctionNode::class, $node);

        return $node;
    }
}
