<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\CallGraphBuilder;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\Core\Semantic\InferredFunctionIndex;
use KaririCode\Parser\Core\Semantic\PhpTypeTransfer;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationFlowAndInterproceduralTest extends TestCase
{
    /** @return iterable<string, array{FlowEdgeKind, bool}> */
    public static function edgeKinds(): iterable
    {
        foreach ([FlowEdgeKind::Exception, FlowEdgeKind::CatchMatch, FlowEdgeKind::Iterate, FlowEdgeKind::Exhausted, FlowEdgeKind::CaseMatch, FlowEdgeKind::CaseMiss] as $kind) {
            yield $kind->name => [$kind, true];
        }
        foreach ([FlowEdgeKind::FinallyEnter, FlowEdgeKind::CatchMiss, FlowEdgeKind::Break_, FlowEdgeKind::Continue_] as $kind) {
            yield $kind->name => [$kind, false];
        }
    }

    #[DataProvider('edgeKinds')]
    #[Test]
    public function edgeKindsPreserveOrQuarantineIndependently(FlowEdgeKind $edge, bool $quarantined): void
    {
        $input = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::Integer));
        $node = new VariableNode('$x', Span::zero());
        $state = (new PhpTypeTransfer())->transfer(node: $node, input: $input, edge: $edge);
        self::assertInstanceOf(TypeEnvironment::class, $state);
        self::assertSame($quarantined, $state->isQuarantined());

        if (!$quarantined) {
            self::assertTrue($state->equivalent($input));
        }
    }

    #[Test]
    public function reachabilityTerminatesOnCyclesAndExcludesDisconnectedVertices(): void
    {
        $graph = new ControlFlowGraph(
            entry: 0,
            exit: 3,
            vertices: [null, null, null, null, null],
            edges: [
                0 => [['to' => 1, 'kind' => FlowEdgeKind::Next]],
                1 => [['to' => 2, 'kind' => FlowEdgeKind::TrueBranch], ['to' => 3, 'kind' => FlowEdgeKind::FalseBranch]],
                2 => [['to' => 1, 'kind' => FlowEdgeKind::Next]],
            ],
        );
        self::assertEqualsCanonicalizing([0, 1, 2, 3], $graph->reachable());
        self::assertSame([], $graph->successors(4));
    }

    #[Test]
    public function keyCandidateBoundsAndJoinPreserveEveryAlternative(): void
    {
        $type = AbstractType::of(Kind::Integer);
        $input = TypeEnvironment::empty();
        $left = $input->assign(variable: '$k', type: $type, keys: [4, 2, 1, 3]);
        $right = $input->assign(variable: '$k', type: $type, keys: [8, 6, 5, 7]);
        $joined = $left->join($right);
        self::assertSame(range(1, 8), $joined->keyCandidates('$k'));
        self::assertNull($joined->join($input->assign(variable: '$k', type: $type, keys: [9]))->keyCandidates('$k'));
        self::assertNull($joined->bindReference('$alias', '$k')->keyCandidates('$k'));
        self::assertNull($joined->invalidateAliases()->keyCandidates('$k'));

        for ($i = 0; $i < 128; ++$i) {
            $input = $input->assign(variable: '$v' . $i, type: $type, keys: [$i]);
        }

        self::assertSame([0], $input->keyCandidates('$v0'));
        self::assertNull($input->assign(variable: '$extra', type: $type, keys: [1])->keyCandidates('$v0'));
    }

    #[Test]
    public function genericDefaultDoesNotSilentlyEnableSpecialization(): void
    {
        $unit = self::block('function f(bool $x): int|bool { if ($x) { return 1; } return false; }');
        $call = self::block('\f(true);')->statements()[0]->children()[0];
        self::assertInstanceOf(FunctionCallNode::class, $call);
        $generic = InferredFunctionIndex::fromGlobalBlock($unit);
        $specialized = InferredFunctionIndex::fromGlobalBlock($unit, true);
        self::assertNotNull($generic);
        self::assertNotNull($specialized);
        $argument = AbstractType::of(Kind::True_);
        $general = $generic->resolveSpecialized($call, [$argument]);
        $precise = $specialized->resolveSpecialized($call, [$argument]);
        self::assertNotNull($general);
        self::assertNotNull($precise);
        self::assertTrue($general->returnType->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
        self::assertTrue($precise->returnType->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function multipleDependentCallersReceiveNewSummary(): void
    {
        $unit = self::block('function a() { return \leaf(); } function b() { return \leaf(); } function c() { return \b(); } function leaf() { return true; }');
        $index = InferredFunctionIndex::fromGlobalBlock($unit);
        self::assertNotNull($index);
        $graph = CallGraphBuilder::fromUnit($unit);
        self::assertNotNull($graph);
        self::assertEqualsCanonicalizing(['a', 'b'], $graph->callersOf('leaf'));

        foreach (['a', 'b', 'c'] as $name) {
            $call = self::block('\\' . $name . '();')->statements()[0]->children()[0];
            self::assertInstanceOf(FunctionCallNode::class, $call);
            $summary = $index->resolve($call);
            self::assertNotNull($summary);
            self::assertTrue($summary->returnType->equivalent(AbstractType::of(Kind::True_)));
        }
    }

    private static function block(string $source): BlockNode
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);

        return $parsed->ast;
    }
}
