<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ReturnNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\ArrayKeyPresence;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConcreteSemanticOracleTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/../Fixture/concrete-semantic-oracle.php';

    /** @return iterable<string, array{string}> */
    public static function supportedCases(): iterable
    {
        foreach (['plain_copy', 'live_reference', 'separate_then_detach', 'dead_reference', 'branch_rebind', 'optional_key', 'normalized_key', 'nested_extract'] as $name) {
            yield $name => ['kcode_oracle_' . $name];
        }
    }

    #[DataProvider('supportedCases')]
    #[Test]
    public function nativeOutcomesAreIncludedInAbstractState(string $function): void
    {
        $state = self::analyse($function);
        self::assertFalse($state->isInvalidated(), $function);
        foreach ([false, true] as $flag) {
            $native = self::native($function, $flag);
            foreach ($native as $variable => $value) {
                $name = '$' . $variable;
                $type = $state->types->typeOf($name);
                self::assertTrue($type->contains(self::kind($value)), $function . ':' . $name);
                self::assertFalse($type->isUnknown(), 'Unexpected loss of all precision: ' . $name);
                if (is_array($value)) {
                    $snapshot = $state->arrays->valueOf($name);
                    self::assertNotNull($snapshot, $name);
                    self::assertArrayContainsConcrete(snapshot: $snapshot, concrete: $value, path: $name);
                } else {
                    $points = $state->points->pointsTo($name);
                    self::assertTrue($points->mayBeNonHeap, $name);
                }
            }
        }
    }

    #[Test]
    public function joinedBranchResultsRetainBothConcreteKindsAndOptionalPresence(): void
    {
        $branch = self::analyse('kcode_oracle_branch_rebind');
        self::assertFalse($branch->isInvalidated());
        $false = self::native('kcode_oracle_branch_rebind', false);
        $true = self::native('kcode_oracle_branch_rebind', true);
        self::assertFalse($false['x']);
        self::assertSame(1, $true['x']);
        $expected = AbstractType::of(self::kind($false['x']), self::kind($true['x']));
        self::assertTrue($branch->types->typeOf('$x')->equivalent($expected));

        $optional = self::analyse('kcode_oracle_optional_key');
        $snapshot = $optional->arrays->valueOf('$a');
        self::assertNotNull($snapshot);
        self::assertSame(ArrayKeyPresence::Required, $snapshot->presence(0));
        self::assertSame(ArrayKeyPresence::Optional, $snapshot->presence(1));
        self::assertSame(ArrayKeyPresence::Absent, $snapshot->presence(2));
        self::assertNull($snapshot->read(1));
        self::assertNotNull($cell = $snapshot->readIfPresent(1));
        self::assertTrue($cell->type->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function unsupportedPendingDetachFailsClosedRatherThanInventingFacts(): void
    {
        $function = 'kcode_oracle_unsupported_pending_detach';
        $native = self::native($function, false);
        self::assertArrayHasKey('a', $native);
        self::assertArrayHasKey('b', $native);
        $state = self::analyse($function);
        self::assertTrue($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$a')->isUnknown());
        self::assertNull($state->arrays->valueOf('$a'));
    }

    /** @return array<string, mixed> */
    private static function native(string $function, bool $flag): array
    {
        require_once self::FIXTURE;
        self::assertTrue(str_starts_with($function, 'kcode_oracle_'));
        self::assertIsCallable($function);
        $result = $function($flag);
        self::assertIsArray($result);
        $observations = [];
        foreach ($result as $name => $value) {
            self::assertIsString($name);
            $observations[$name] = $value;
        }

        return $observations;
    }

    private static function analyse(string $function): HeapFlowState
    {
        $source = file_get_contents(self::FIXTURE);
        self::assertIsString($source);
        $parsed = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($parsed->hasErrors());
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        foreach ($parsed->ast->statements() as $node) {
            if (!$node instanceof FunctionNode || $node->name() !== $function) {
                continue;
            }

            self::assertInstanceOf(BlockNode::class, $body = $node->body());
            $statements = $body->statements();
            self::assertInstanceOf(ReturnNode::class, array_pop($statements));
            $graph = ControlFlowBuilder::build(new BlockNode($statements, $body->span()));
            self::assertNotNull($graph);
            $domain = new PhpHeapTransfer(scopeId: $function, trackLocalReferences: true);
            $initial = HeapFlowState::empty()->assign('$flag', AbstractType::of(Kind::False_, Kind::True_), PointsToSet::nonHeap());
            $states = DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $initial);
            self::assertNotNull($states);
            self::assertArrayHasKey($graph->exit, $states);

            return $states[$graph->exit];
        }

        self::fail('Missing oracle function: ' . $function);
    }

    /** @param array<array-key, mixed> $concrete */
    private static function assertArrayContainsConcrete(ArraySnapshot $snapshot, array $concrete, string $path): void
    {
        foreach ($concrete as $key => $value) {
            $location = $path . '[' . $key . ']';
            self::assertNotSame(ArrayKeyPresence::Absent, $snapshot->presence($key), $location);
            self::assertNotNull($cell = $snapshot->readIfPresent($key), $location);
            self::assertTrue($cell->type->contains(self::kind($value)), $location);
            if (is_array($value)) {
                self::assertNotNull($cell->array, $location);
                self::assertArrayContainsConcrete(snapshot: $cell->array, concrete: $value, path: $location);
            } else {
                self::assertTrue($cell->points->mayBeNonHeap, $location);
            }
        }

        $ordered = $snapshot->orderedCells();
        if ($ordered !== null) {
            self::assertSame(array_keys($concrete), array_keys($ordered), $path);
        }
    }

    private static function kind(mixed $value): Kind
    {
        return match (true) {
            $value === null => Kind::Null_,
            $value === false => Kind::False_,
            $value === true => Kind::True_,
            is_int($value) => Kind::Integer,
            is_float($value) => Kind::Float_,
            is_string($value) => Kind::String_,
            is_array($value) => Kind::Array_,
            default => throw new \LogicException('Unsupported concrete fixture value'),
        };
    }
}
