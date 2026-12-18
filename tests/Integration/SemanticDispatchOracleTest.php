<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\NopNode;
use KaririCode\Parser\Core\AST\Stmt\ReturnNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\PhpArrayValues;
use KaririCode\Parser\Core\Semantic\PhpExpressionTypes;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\PhpTypeTransfer;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SemanticDispatchOracleTest extends TestCase
{
    /** @return iterable<string, array{TokenKind, string, AbstractType}> */
    public static function scalarCases(): iterable
    {
        yield 'null' => [TokenKind::KwNull, 'null', AbstractType::of(Kind::Null_)];
        yield 'false' => [TokenKind::KwFalse, 'false', AbstractType::of(Kind::False_)];
        yield 'true' => [TokenKind::KwTrue, 'true', AbstractType::of(Kind::True_)];
        yield 'zero' => [TokenKind::LiteralInteger, '0', AbstractType::of(Kind::Integer)];
        yield 'decimal limit' => [TokenKind::LiteralInteger, '999999999', AbstractType::of(Kind::Integer)];
        yield 'decimal beyond portable bound' => [TokenKind::LiteralInteger, '1000000000', AbstractType::of(Kind::Integer, Kind::Float_)];
        yield 'hex' => [TokenKind::LiteralInteger, '0xFF', AbstractType::of(Kind::Integer, Kind::Float_)];
        yield 'float' => [TokenKind::LiteralFloat, '1.5', AbstractType::of(Kind::Float_)];
        yield 'string' => [TokenKind::LiteralString, "'x'", AbstractType::of(Kind::String_)];
    }

    #[DataProvider('scalarCases')]
    #[Test]
    public function scalarDispatchAcrossBothTransfers(TokenKind $kind, string $value, AbstractType $expected): void
    {
        $span = Span::zero();
        $literal = new LiteralNode($kind, $value, $span);
        $typeInput = TypeEnvironment::empty()->assign('$keep', AbstractType::of(Kind::String_));
        $heapInput = HeapFlowState::empty()->assign('$keep', AbstractType::of(Kind::String_), PointsToSet::nonHeap());
        self::assertTrue((new PhpExpressionTypes())->evaluate($literal, $typeInput)->equivalent($expected));
        $assign = new AssignNode(operator: TokenKind::Assign, target: new VariableNode('$x', $span), value: $literal, nodeSpan: $span);
        $type = (new PhpTypeTransfer())->transfer($assign, $typeInput, FlowEdgeKind::Next);
        $heap = (new PhpHeapTransfer('dispatch'))->transfer($assign, $heapInput, FlowEdgeKind::Next);
        self::assertNotNull($type);
        self::assertNotNull($heap);
        self::assertFalse($type->isQuarantined());
        self::assertFalse($heap->isInvalidated());
        self::assertTrue($type->typeOf('$x')->equivalent($expected));
        self::assertTrue($heap->types->typeOf('$x')->equivalent($expected));
        self::assertTrue($heap->points->pointsTo('$x')->equivalent(PointsToSet::nonHeap()));
        self::assertTrue($heap->types->typeOf('$keep')->equivalent(AbstractType::of(Kind::String_)));
    }

    /** @return iterable<string, array{TokenKind, string, int|string|null}> */
    public static function keyCases(): iterable
    {
        yield 'zero' => [TokenKind::LiteralInteger, '0', 0];
        yield 'decimal maximum' => [TokenKind::LiteralInteger, '999999999', 999999999];
        yield 'large decimal' => [TokenKind::LiteralInteger, '1000000000', null];
        yield 'hex' => [TokenKind::LiteralInteger, '0xFF', null];
        yield 'numeric string' => [TokenKind::LiteralString, "'12'", 12];
        yield 'leading zero' => [TokenKind::LiteralString, "'012'", '012'];
        yield 'negative string' => [TokenKind::LiteralString, "'-12'", -12];
        yield 'empty string' => [TokenKind::LiteralString, "''", ''];
        yield 'colon and dash' => [TokenKind::LiteralString, "'a:b-c_0'", 'a:b-c_0'];
        yield 'double quoted' => [TokenKind::LiteralString, '"12"', null];
        yield 'non-simple string' => [TokenKind::LiteralString, "'a b'", null];
        yield 'float' => [TokenKind::LiteralFloat, '12', null];
        yield 'unsupported token' => [TokenKind::LiteralEncapsedString, "'12'", null];
    }

    #[DataProvider('keyCases')]
    #[Test]
    public function arrayKeyDispatchRetainsOnlySupportedExactValues(TokenKind $kind, string $value, int|string|null $expected): void
    {
        $node = new LiteralNode($kind, $value, Span::zero());
        $values = new PhpArrayValues();
        self::assertSame($expected, $values->key($node));
        self::assertSame($expected === null ? null : [$expected], $values->keys($node, HeapFlowState::empty()));
    }

    #[Test]
    public function classConstructionUsesOnlyTrustedUnparenthesizedNames(): void
    {
        $span = Span::zero();
        $name = new NameNode('Service', $span);
        $input = TypeEnvironment::empty();
        $generic = AbstractType::of(Kind::Object_);
        $resolved = new PhpExpressionTypes(static fn(NameNode $node): ?string => $node->name() === 'Service' ? '\\App\\Service' : null);
        $named = new NewNode($name, [], $span);
        self::assertTrue($resolved->evaluate($named, $input)->equivalent(AbstractType::exactObject('App\\Service')));
        self::assertTrue((new PhpExpressionTypes())->evaluate($named, $input)->equivalent($generic));
        foreach ([new NameNode('Unknown', $span), $name->withAttribute('parenthesized', true), new VariableNode('$class', $span)] as $class) {
            self::assertTrue($resolved->evaluate(new NewNode($class, [], $span), $input)->equivalent($generic));
        }
        $emptyResolver = new PhpExpressionTypes(static fn(NameNode $node): string => '\\');
        self::assertTrue($emptyResolver->evaluate($named, $input)->equivalent($generic));
    }

    #[Test]
    public function namedLocalDispatchRejectsDynamicAndAmbientVariables(): void
    {
        $span = Span::zero();
        foreach (['$x', '$_local', '$ação', '$THIS', '$globals'] as $name) {
            self::assertSame($name, PhpExpressionTypes::localName(new VariableNode($name, $span)));
        }
        foreach (['$this', '$GLOBALS', '$_SERVER', '$_GET', '$_POST', '$_FILES', '$_COOKIE', '$_SESSION', '$_REQUEST', '$_ENV', '$', '$9', 'missingDollar'] as $name) {
            self::assertNull(PhpExpressionTypes::localName(new VariableNode($name, $span)));
        }
        $dynamic = new VariableNode(name: '$x', nodeSpan: $span, nameExpression: new VariableNode('$name', $span));
        self::assertNull(PhpExpressionTypes::localName($dynamic));
        $input = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::Integer));
        self::assertTrue((new PhpExpressionTypes())->evaluate($dynamic, $input)->isUnknown());
        self::assertTrue((new PhpExpressionTypes())->evaluate(new NameNode('C', $span), $input)->isUnknown());
    }

    #[Test]
    public function everyEdgeHasExplicitPreservationOrFallbackContract(): void
    {
        $span = Span::zero();
        $nop = new NopNode($span);
        $type = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::Integer));
        $heap = HeapFlowState::empty()->assign('$x', AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
        $typeTransfer = new PhpTypeTransfer();
        $heapTransfer = new PhpHeapTransfer('dispatch');
        foreach (FlowEdgeKind::cases() as $edge) {
            $typeResult = $typeTransfer->transfer($nop, $type, $edge);
            self::assertNotNull($typeResult);
            $unknown = in_array($edge, [FlowEdgeKind::Exception, FlowEdgeKind::CatchMatch, FlowEdgeKind::Iterate, FlowEdgeKind::Exhausted, FlowEdgeKind::CaseMatch, FlowEdgeKind::CaseMiss], true);
            self::assertSame($unknown, $typeResult->isQuarantined(), $edge->name);
            if (!$unknown) {
                self::assertSame($type, $typeResult);
            }

            $node = match ($edge) {
                FlowEdgeKind::Return_ => new ReturnNode(null, $span),
                FlowEdgeKind::TrueBranch => new LiteralNode(TokenKind::KwTrue, 'true', $span),
                FlowEdgeKind::FalseBranch => new LiteralNode(TokenKind::KwFalse, 'false', $span),
                default => $nop,
            };
            $heapResult = $heapTransfer->transfer($node, $heap, $edge);
            self::assertNotNull($heapResult);
            $preserves = in_array($edge, [FlowEdgeKind::Next, FlowEdgeKind::TrueBranch, FlowEdgeKind::FalseBranch, FlowEdgeKind::Return_, FlowEdgeKind::FinallyEnter, FlowEdgeKind::CatchMiss, FlowEdgeKind::Break_, FlowEdgeKind::Continue_], true);
            self::assertSame(!$preserves, $heapResult->isInvalidated(), $edge->name);
            if ($preserves) {
                self::assertTrue($heapResult->equivalent($heap));
            }
        }
    }
}
