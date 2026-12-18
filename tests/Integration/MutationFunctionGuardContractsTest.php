<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\FunctionEffectSummary;
use KaririCode\Parser\Core\Semantic\FunctionInferenceFrame;
use KaririCode\Parser\Core\Semantic\FunctionParameterEffect;
use KaririCode\Parser\Core\Semantic\FunctionSummaryJoin;
use KaririCode\Parser\Core\Semantic\InferredFunctionValue;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationFunctionGuardContractsTest extends TestCase
{
    #[Test]
    public function summaryParameterLimitIsInclusive(): void
    {
        $int = AbstractType::of(Kind::Integer);
        $parameters = array_fill(0, 16, new FunctionParameterEffect($int));
        self::assertCount(16, (new FunctionEffectSummary($parameters, $int))->parameters);
        $this->expectException(\InvalidArgumentException::class);
        new FunctionEffectSummary([...$parameters, new FunctionParameterEffect($int)], $int);
    }

    #[DataProvider('invalidProjections')]
    #[Test]
    public function projectionRejectsEachInvalidCondition(string $case): void
    {
        $int = AbstractType::of(Kind::Integer);
        $parameter = new FunctionParameterEffect($int, $case === 'replacement' ? $int : null);
        $this->expectException(\InvalidArgumentException::class);
        new FunctionEffectSummary(
            parameters: [$parameter],
            returnType: $case === 'bottom' ? AbstractType::bottom() : $int,
            returnArgument: $case === 'index' ? 1 : 0,
        );
    }

    /** @return iterable<string, array{string}> */
    public static function invalidProjections(): iterable
    {
        foreach (['replacement', 'bottom', 'index'] as $case) {
            yield $case => [$case];
        }
    }

    #[Test]
    public function nonScalarReturnRequiresProjectionAndJoinPreservesIt(): void
    {
        $array = AbstractType::of(Kind::Array_);
        $parameter = new FunctionParameterEffect($array);
        $summary = new FunctionEffectSummary([$parameter], $array, 0, false);
        $joined = FunctionSummaryJoin::merge($summary, $summary);
        self::assertNotNull($joined);
        self::assertSame(0, $joined->returnArgument);
        self::assertTrue($joined->returnType->equivalent($array));
        $this->expectException(\InvalidArgumentException::class);
        new FunctionEffectSummary([$parameter], $array);
    }

    #[Test]
    public function differentNonScalarProjectionsCannotBeJoined(): void
    {
        $array = AbstractType::of(Kind::Array_);
        $parameters = [new FunctionParameterEffect($array), new FunctionParameterEffect($array)];
        $left = new FunctionEffectSummary($parameters, $array, 0);
        $right = new FunctionEffectSummary($parameters, $array, 1);
        self::assertNull(FunctionSummaryJoin::merge($left, $right));
        self::assertNull(FunctionSummaryJoin::merge($right, $left));
    }

    #[Test]
    public function parameterCountAndActualCountAreIndependentGuards(): void
    {
        $params = [];
        for ($i = 0; $i < 16; ++$i) {
            $params[] = self::parameter('p' . $i);
        }

        $int = AbstractType::of(Kind::Integer);
        self::assertNotNull(FunctionInferenceFrame::fromParameters($params));
        self::assertNotNull(FunctionInferenceFrame::fromParameters($params, array_fill(0, 16, $int)));
        self::assertNull(FunctionInferenceFrame::fromParameters($params, array_fill(0, 15, $int)));
        self::assertNull(FunctionInferenceFrame::fromParameters($params, array_fill(0, 17, $int)));
        $overflow = [...$params, self::parameter('extra')];
        self::assertNull(FunctionInferenceFrame::fromParameters($overflow));
        self::assertNull(FunctionInferenceFrame::fromParameters($overflow, array_fill(0, 17, $int)));
    }

    #[Test]
    public function parameterFeaturesAreRejectedIndependently(): void
    {
        self::assertNotNull(FunctionInferenceFrame::fromParameters([self::parameter('x')]));
        self::assertNull(FunctionInferenceFrame::fromParameters([self::parameter('x', variadic: true)]));
        self::assertNull(FunctionInferenceFrame::fromParameters([self::parameter('x', promoted: true)]));
        self::assertNull(FunctionInferenceFrame::fromParameters([self::parameter('x', default: true)]));
        self::assertNull(FunctionInferenceFrame::fromParameters([self::parameter('x'), self::parameter('x')]));
    }

    #[Test]
    public function referenceReplacementRejectsProjectionAndNonScalarSeparately(): void
    {
        $int = AbstractType::of(Kind::Integer);
        $frame = FunctionInferenceFrame::fromParameters([self::parameter('x', byRef: true)]);
        self::assertNotNull($frame);
        self::assertNull($frame->assign('$x', new InferredFunctionValue($int, 0)));
        self::assertNull($frame->assign('$x', new InferredFunctionValue(AbstractType::of(Kind::Array_))));
        $updated = $frame->assign('$x', new InferredFunctionValue($int));
        self::assertNotNull($updated);
        $summary = $updated->summary(new InferredFunctionValue($int));
        self::assertNotNull($summary);
        self::assertNotNull($summary->parameters[0]->replacement);
        self::assertTrue($summary->parameters[0]->replacement->equivalent($int));
        self::assertNull($frame->summary(new InferredFunctionValue($int)));
    }

    #[Test]
    public function localBudgetAllowsOverwriteAtCapacity(): void
    {
        $frame = FunctionInferenceFrame::fromParameters([]);
        self::assertNotNull($frame);
        $value = new InferredFunctionValue(AbstractType::of(Kind::Integer));
        for ($i = 0; $i < 64; ++$i) {
            $frame = $frame->assign('$v' . $i, $value);
            self::assertNotNull($frame);
        }

        self::assertNull($frame->assign('$overflow', $value));
        $updated = $frame->assign('$v0', new InferredFunctionValue(AbstractType::of(Kind::String_)));
        self::assertNotNull($updated);
        $actual = $updated->value(new VariableNode('$v0', Span::zero()));
        self::assertNotNull($actual);
        self::assertTrue($actual->type->equivalent(AbstractType::of(Kind::String_)));
    }

    private static function parameter(string $name, bool $variadic = false, bool $promoted = false, bool $default = false, bool $byRef = false): ParamNode
    {
        return new ParamNode(
            type: new TypeNode(name: 'int', isNullable: false, isUnion: false, isIntersection: false, parts: [], nodeSpan: Span::zero()),
            name: $name,
            default: $default ? new LiteralNode(literalKind: TokenKind::LiteralInteger, value: '1', nodeSpan: Span::zero()) : null,
            variadic: $variadic,
            byRef: $byRef,
            visibility: $promoted ? Visibility::Public : null,
            isReadonly: false,
            hooks: [],
            nodeSpan: Span::zero(),
        );
    }
}
