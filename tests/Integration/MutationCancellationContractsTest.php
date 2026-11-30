<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\AST\Stmt\NopNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Semantic\ControlFlowGraph;
use KaririCode\Parser\Semantic\DataFlowOptions;
use KaririCode\Parser\Semantic\DataFlowSolver;
use KaririCode\Parser\Semantic\PhpTypeTransfer;
use KaririCode\Parser\Semantic\TypeEnvironment;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MutationCancellationContractsTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function checkpointCases(): iterable
    {
        yield 'source' => ['source', 1];
        yield 'token' => ['token', 1];
        yield 'EOF token' => ['eof', 1];
        yield 'recursion' => ['recursion', 1];
        yield 'observation entry' => ['observe', 1];
        yield 'observation depth' => ['observe', 2];
        yield 'CFG statement' => ['cfg', 1];
        yield 'CFG vertex' => ['cfg', 3];
        yield 'solver vertex' => ['solver', 1];
        yield 'solver edge' => ['solver', 3];
    }

    #[DataProvider('checkpointCases')]
    public function testCancellationCannotBeLostAtWorkBoundaries(string $operation, int $cancelAt): void
    {
        $probes = 0;
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(isCancelled: static function () use (&$probes, $cancelAt): bool {
            return ++$probes >= $cancelAt;
        }), $bag);

        try {
            self::exercise($operation, $budget);
            self::fail('Cancellation was ignored at ' . $operation);
        } catch (\RuntimeException $exception) {
            self::assertSame('Parse resource budget exhausted', $exception->getMessage());
            self::assertSame($cancelAt, $probes);
            $errors = $bag->errors();
            self::assertCount(1, $errors);
            self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $errors[0]->code);
            self::assertStringContainsString('cancelled', $errors[0]->message);
        }
    }

    private static function exercise(string $operation, ResourceBudget $budget): void
    {
        $span = Span::zero();

        switch ($operation) {
            case 'source':
                $budget->acceptSource('');
                break;
            case 'token':
                $budget->chargeToken(new Token(TokenKind::Semicolon, ';', $span));
                break;
            case 'eof':
                $budget->chargeToken(new Token(TokenKind::Eof, '', $span));
                break;
            case 'recursion':
                $budget->enter($span);
                $budget->leave();
                break;
            case 'observe':
                $budget->observe(new NopNode($span));
                break;
            case 'cfg':
                ControlFlowBuilder::build(new BlockNode([new NopNode($span)], $span), $budget);
                break;
            case 'solver':
                $graph = new ControlFlowGraph(entry: 0, exit: 1, vertices: [null, null], edges: [0 => [['to' => 1, 'kind' => FlowEdgeKind::Next]]]);
                DataFlowSolver::solve(graph: $graph, domain: new PhpTypeTransfer(), initial: TypeEnvironment::empty(), options: new DataFlowOptions(budget: $budget));
                break;
            default:
                throw new \LogicException('Unknown operation');
        }
    }

    public function testNonCancelledWorkCompletesWithoutResourceDiagnostics(): void
    {
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(isCancelled: static fn(): bool => false), $bag);

        foreach (['source', 'token', 'eof', 'recursion', 'observe', 'cfg', 'solver'] as $operation) {
            self::exercise($operation, $budget);
        }

        self::assertSame([], $bag->errors());
    }
}
