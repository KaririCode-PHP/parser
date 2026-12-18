<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\FunctionEffectSummary;
use KaririCode\Parser\Core\Semantic\FunctionParameterEffect;
use KaririCode\Parser\Core\Semantic\FunctionSummaryJoin;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\PhpTypeTransfer;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationFlowEdgeSummaryContractsTest extends TestCase
{
    /** @return iterable<string, array{FlowEdgeKind}> */
    public static function unknownEdges(): iterable
    {
        foreach ([FlowEdgeKind::Exception, FlowEdgeKind::CatchMatch, FlowEdgeKind::Iterate, FlowEdgeKind::Exhausted, FlowEdgeKind::CaseMatch, FlowEdgeKind::CaseMiss] as $edge) {
            yield $edge->name => [$edge];
        }
    }

    #[DataProvider('unknownEdges')]
    #[Test]
    public function unknownEdgesInvalidateTypeFacts(FlowEdgeKind $edge): void
    {
        $input = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::Integer));
        $node = new LiteralNode(literalKind: TokenKind::KwTrue, value: 'true', nodeSpan: Span::zero());
        $output = (new PhpTypeTransfer())->transfer(node: $node, input: $input, edge: $edge);
        self::assertInstanceOf(TypeEnvironment::class, $output);
        self::assertTrue($output->isQuarantined());
    }

    /** @return iterable<string, array{FlowEdgeKind}> */
    public static function preservingEdges(): iterable
    {
        foreach ([FlowEdgeKind::FinallyEnter, FlowEdgeKind::CatchMiss, FlowEdgeKind::Break_, FlowEdgeKind::Continue_] as $edge) {
            yield $edge->name => [$edge];
        }
    }

    #[DataProvider('preservingEdges')]
    #[Test]
    public function structuralEdgesDoNotReexecuteVertex(FlowEdgeKind $edge): void
    {
        $span = Span::zero();
        $node = new ExpressionStmtNode(new LiteralNode(literalKind: TokenKind::KwTrue, value: 'true', nodeSpan: $span), $span);
        $types = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::Integer));
        $heap = HeapFlowState::empty()->withTypes($types);
        self::assertSame($types, (new PhpTypeTransfer())->transfer(node: $node, input: $types, edge: $edge));
        self::assertSame($heap, (new PhpHeapTransfer('test'))->transfer(node: $node, input: $heap, edge: $edge));
    }

    #[Test]
    public function summaryJoinPreservesMayThrowAcrossEitherPath(): void
    {
        $safe = new FunctionEffectSummary(parameters: [], returnType: AbstractType::of(Kind::True_), mayThrow: false);
        $throwing = new FunctionEffectSummary(parameters: [], returnType: AbstractType::of(Kind::False_), mayThrow: true);
        foreach ([[$safe, $throwing], [$throwing, $safe]] as [$left, $right]) {
            $joined = FunctionSummaryJoin::merge($left, $right);
            self::assertNotNull($joined);
            self::assertTrue($joined->mayThrow);
            self::assertTrue($joined->returnType->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
        }
        $joined = FunctionSummaryJoin::merge($safe, $safe);
        self::assertNotNull($joined);
        self::assertFalse($joined->mayThrow);
    }

    #[Test]
    public function summaryJoinRejectsDifferentAcceptanceEscapeAndReferenceModes(): void
    {
        $int = AbstractType::of(Kind::Integer);
        $string = AbstractType::of(Kind::String_);
        $base = self::summary(new FunctionParameterEffect($int));

        foreach ([
            new FunctionParameterEffect($string),
            new FunctionParameterEffect(accepted: $int, exposes: true),
            new FunctionParameterEffect(accepted: $int, replacement: $int),
        ] as $different) {
            $other = self::summary($different);
            self::assertNull(FunctionSummaryJoin::merge($base, $other));
            self::assertNull(FunctionSummaryJoin::merge($other, $base));
        }
    }

    #[Test]
    public function summaryJoinCombinesUnconditionalReferenceWrites(): void
    {
        $accepted = AbstractType::of(Kind::Integer);
        $left = self::summary(new FunctionParameterEffect($accepted, AbstractType::of(Kind::True_)));
        $right = self::summary(new FunctionParameterEffect($accepted, AbstractType::of(Kind::False_)));
        $joined = FunctionSummaryJoin::merge($left, $right);
        self::assertNotNull($joined);
        $replacement = $joined->parameters[0]->replacement;
        self::assertNotNull($replacement);
        self::assertTrue($replacement->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
    }

    private static function summary(FunctionParameterEffect $parameter): FunctionEffectSummary
    {
        return new FunctionEffectSummary([$parameter], AbstractType::of(Kind::Null_));
    }
}
