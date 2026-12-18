<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\NominalPredicateRefinement;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use KaririCode\Parser\Core\Semantic\PredicateRefiner;
use KaririCode\Parser\Core\Semantic\PhpExpressionTypes;
use KaririCode\Parser\Core\Semantic\PhpTypeTransfer;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PhpTypeTransferTest extends TestCase
{
    #[Test]
    public function literalAssignmentAndCopyPreserveOtherFacts(): void
    {
        $state = self::analyse('$x = 1; $y = $x; $z = false; $s = "abc"; $f = 1.5; $n = null;');
        self::assertTrue($state->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->typeOf('$z')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->typeOf('$s')->equivalent(AbstractType::of(Kind::String_)));
        self::assertTrue($state->typeOf('$f')->equivalent(AbstractType::of(Kind::Float_)));
        self::assertTrue($state->typeOf('$n')->equivalent(AbstractType::of(Kind::Null_)));
    }

    #[Test]
    public function branchJoinRetainsBothExactClassAlternatives(): void
    {
        $state = self::analyse('if ($flag) { $x = new A(); } else { $x = new B(); }');
        self::assertSame(['a', 'b'], $state->typeOf('$x')->exactClasses());
        self::assertNull($state->typeOf('$x')->exactClass());
    }

    #[Test]
    public function missingBranchAssignmentJoinsToUnknown(): void
    {
        $state = self::analyse('if ($flag) { $x = new A(); }');
        self::assertTrue($state->typeOf('$x')->isUnknown());
    }

    #[Test]
    public function loopConvergesWithZeroIterationAndBackEdge(): void
    {
        $state = self::analyse('$x = new A(); while ($flag) { $x = new B(); }');
        self::assertSame(['a', 'b'], $state->typeOf('$x')->exactClasses());
    }

    #[Test]
    public function nullGuardRefinesBothBranches(): void
    {
        $initial = TypeEnvironment::empty()->assign('$x', AbstractType::exactObject('A')->join(AbstractType::of(Kind::Null_)));
        $state = self::analyse('if ($x !== null) { $y = $x; } else { $y = 1; }', $initial);
        $expected = AbstractType::exactObject('A')->join(AbstractType::of(Kind::Integer));
        self::assertTrue($state->typeOf('$y')->equivalent($expected));
    }

    #[Test]
    public function reversedNullGuardPrunesContradictoryBranch(): void
    {
        $initial = TypeEnvironment::empty()->assign('$x', AbstractType::exactObject('A'));
        $state = self::analyse('if (null === $x) { $y = new B(); } else { $y = $x; }', $initial);
        self::assertSame('a', $state->typeOf('$y')->exactClass());
    }

    #[Test]
    public function literalGuardExcludesImpossiblePath(): void
    {
        $state = self::analyse('if (false) { $x = new A(); } else { $x = new B(); }');
        self::assertSame('b', $state->typeOf('$x')->exactClass());
    }

    #[Test]
    public function unknownEffectsInvalidateFacts(): void
    {
        foreach (['mutate($x);', '$$name = 1;', '$ref =& $x;', '$x += 1;'] as $effect) {
            $state = self::analyse('$x = new A(); ' . $effect);
            self::assertTrue($state->typeOf('$x')->isUnknown(), $effect);
        }
    }

    #[Test]
    public function unknownConstructionClearsOldFactsAndRetainsObjectCategory(): void
    {
        $state = self::analyse('$x = 1; $y = new $class();');
        self::assertTrue($state->typeOf('$x')->isUnknown());
        self::assertTrue($state->typeOf('$y')->equivalent(AbstractType::of(Kind::Object_)));
    }

    #[Test]
    public function missingLexicalResolverNeverInventsExactClass(): void
    {
        $state = self::analyse('$x = new A();', null, new PhpTypeTransfer());
        self::assertTrue($state->typeOf('$x')->equivalent(AbstractType::of(Kind::Object_)));
    }

    #[Test]
    public function exceptionalPathDoesNotReceiveSuccessfulAssignment(): void
    {
        $state = self::analyse('try { $x = new A(); } catch (E $e) { $x = null; }');
        $expected = AbstractType::exactObject('A')->join(AbstractType::of(Kind::Null_));
        // Uncaught exceptions also reach the shared graph exit, so the
        // merged exit cannot certify a successful value.
        self::assertTrue($expected->isSubtypeOf($state->typeOf('$x')));
    }

    #[Test]
    public function referenceExposurePreventsRebuildingUnsoundFacts(): void
    {
        foreach ([
            '$a =& $b; $a = new A(); $b = 1;',
            '$x = new A(); $$name = 1; $x = new A();',
            'mutate($x); $x = new A();',
            '$x = new A($arg); $x = new A();',
            '$x = function () use (&$y) {}; $y = new A();',
            'global $x; $x = new A();',
        ] as $source) {
            $state = self::analyse($source);
            self::assertTrue($state->hasUnknownAliases, $source);
            self::assertTrue($state->typeOf('$x')->isUnknown(), $source);
            self::assertTrue($state->typeOf('$a')->isUnknown(), $source);
            self::assertTrue($state->typeOf('$y')->isUnknown(), $source);
        }
    }

    #[Test]
    public function exposureInOneBranchSurvivesJoinAndReassignment(): void
    {
        $state = self::analyse('if ($flag) { mutate($x); } $x = new A();');
        self::assertTrue($state->hasUnknownAliases);
        self::assertTrue($state->typeOf('$x')->isUnknown());
    }

    #[Test]
    public function exposureOnBackEdgeSurvivesLoopConvergence(): void
    {
        $state = self::analyse('$x = new A(); while ($flag) { mutate($x); } $x = 1;');
        self::assertTrue($state->hasUnknownAliases);
        self::assertTrue($state->typeOf('$x')->isUnknown());
    }

    #[Test]
    public function unknownAliasesCannotBeRecoveredByNarrowingOrJoin(): void
    {
        $precise = TypeEnvironment::empty()->assign('$x', AbstractType::exactObject('A'));
        $exposed = $precise->invalidateAliases();
        self::assertFalse($precise->equivalent($exposed));
        self::assertTrue($precise->join($exposed)->equivalent($exposed));
        self::assertTrue($exposed->join($precise)->equivalent($exposed));
        self::assertTrue($exposed->assign('$x', AbstractType::of(Kind::Integer))->equivalent($exposed));
        $narrowed = $exposed->narrow('$x', AbstractType::of(Kind::Null_));
        self::assertNotNull($narrowed);
        self::assertTrue($narrowed->equivalent($exposed));
    }

    #[Test]
    public function unknownReferencesAndEffectsPreventLaterInference(): void
    {
        foreach ([
            '$ref =& $x;',
            '$$name = 1;',
            'mutate($x);',
            '$y = mutate($x);',
            '$y = new A($x);',
            'global $x;',
            'static $x;',
            'unset($x);',
            '$fn = function () use (&$x) {};',
        ] as $effect) {
            $state = self::analyse('$x = 1; ' . $effect . ' $x = new A(); $ref = $x;');
            self::assertTrue($state->isQuarantined(), $effect);
            self::assertTrue($state->typeOf('$x')->isUnknown(), $effect);
            self::assertTrue($state->typeOf('$ref')->isUnknown(), $effect);
        }
    }

    #[Test]
    public function quarantineSurvivesBranchAndLoopJoins(): void
    {
        foreach ([
            'if ($flag) { $ref =& $x; }',
            'while ($flag) { mutate($x); }',
            'foreach ($items as &$x) {}',
            'switch ($flag) { case 1: break; }',
        ] as $effect) {
            $state = self::analyse('$x = 1; ' . $effect . ' $x = new A();');
            self::assertTrue($state->isQuarantined(), $effect);
            self::assertTrue($state->typeOf('$x')->isUnknown(), $effect);
        }
    }

    #[Test]
    public function unreachableReferenceDoesNotQuarantineReachablePath(): void
    {
        $state = self::analyse('if (false) { $ref =& $x; } $x = new A();');
        self::assertFalse($state->isQuarantined());
        self::assertSame('a', $state->typeOf('$x')->exactClass());
    }

    #[Test]
    public function knownBreakAndContinuePreserveFacts(): void
    {
        $state = self::analyse('$x = new A(); while ($flag) { if ($stop) { break; } continue; }');
        self::assertFalse($state->isQuarantined());
        self::assertSame('a', $state->typeOf('$x')->exactClass());
    }

    #[Test]
    public function guardCannotRestoreFactsAfterUnknownEffect(): void
    {
        $state = self::analyse('mutate($x); if ($x !== null) { $y = $x; } else { $y = 1; }');
        self::assertTrue($state->isQuarantined());
        self::assertTrue($state->typeOf('$y')->isUnknown());
    }

    #[Test]
    public function environmentQuarantineIsAbsorbingAndDistinctFromEmpty(): void
    {
        $empty = TypeEnvironment::empty();
        $known = $empty->assign('$x', AbstractType::of(Kind::Integer));
        $blocked = $known->quarantine();

        self::assertFalse($blocked->equivalent($empty));
        self::assertTrue($blocked->equivalent($empty->quarantine()));
        self::assertTrue($blocked->join($known)->equivalent($known->join($blocked)));
        self::assertTrue($blocked->join($known)->equivalent($blocked));
        self::assertSame($blocked, $blocked->withoutFacts());
        self::assertSame($blocked, $blocked->forget('$x'));
        self::assertSame($blocked, $blocked->narrow('$x', AbstractType::of(Kind::Integer)));
        self::assertNull($blocked->narrow('$x', AbstractType::bottom()));
        self::assertTrue($known->withoutFacts()->equivalent($empty));
        self::assertFalse($known->isQuarantined());
    }

    #[Test]
    public function nativePredicatesAndNegationNarrowBothEdges(): void
    {
        $initial = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::Integer, Kind::String_));
        $state = self::analyse('if (\is_int($x)) { $a = $x; $b = true; } else { $a = 1; $b = $x; }', $initial);
        self::assertTrue($state->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->typeOf('$b')->equivalent(AbstractType::of(Kind::True_, Kind::String_)));
        $state = self::analyse('if (!\is_string($x)) { $a = $x; } else { $a = 1; }', $initial);
        self::assertTrue($state->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function strictBooleanAndNullComparisons(): void
    {
        $initial = TypeEnvironment::empty()->assign('$x', AbstractType::of(...[Kind::True_, Kind::False_, Kind::Null_]));
        $state = self::analyse('if (true === $x) { $y = $x; } elseif ($x === false) { $y = true; } else { $y = $x; }', $initial);
        self::assertTrue($state->typeOf('$y')->equivalent(AbstractType::of(Kind::True_, Kind::Null_)));
    }

    #[Test]
    public function conjunctionAndDisjunctionPreserveOnlyCommonFacts(): void
    {
        $initial = TypeEnvironment::empty()->assign('$x', AbstractType::of(...[Kind::Integer, Kind::String_, Kind::Null_]));
        $state = self::analyse('if (\is_int($x) || \is_string($x)) { $y = $x; } else { $y = 1; }', $initial);
        self::assertTrue($state->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer, Kind::String_)));
        $state = self::analyse('if (\is_int($x) && $x !== null) { $y = $x; } else { $y = 1; }', $initial);
        self::assertTrue($state->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function shortCircuitSkipsUnknownEffectsOnlyWhenProved(): void
    {
        $state = self::analyse('$x = 1; if (false && mutate($x)) { $x = true; }');
        self::assertFalse($state->isQuarantined());
        self::assertTrue($state->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        $state = self::analyse('$x = 1; if ($flag && mutate($x)) { $x = true; }');
        self::assertTrue($state->isQuarantined());
        $state = self::analyse('$x = 1; if (is_int($x)) { $x = true; }');
        self::assertTrue($state->isQuarantined());
    }

    #[Test]
    public function nominalPredicateFiltersExactAlternativesAndRetainsUnknown(): void
    {
        $parsed = (new PhpParser())->parse('<?php class A {} class B extends A {} class C {}');
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $index = NominalTypeIndex::fromBlock($parsed->ast);
        self::assertNotNull($index);
        $domain = new PhpTypeTransfer(predicates: new PredicateRefiner(new NominalPredicateRefinement($index)));
        $type = AbstractType::exactObject('B')->join(AbstractType::exactObject('C'));
        $initial = TypeEnvironment::empty()->assign('$x', $type);
        $state = self::analyse('if ($x instanceof A) { $y = $x; } else { $y = null; }', $initial, $domain);
        self::assertSame(['b'], $state->typeOf('$y')->exactClasses());
        $state = self::analyse('if (!($x instanceof A)) { $y = $x; } else { $y = null; }', $initial, $domain);
        self::assertSame(['c'], $state->typeOf('$y')->exactClasses());
        $initial = TypeEnvironment::empty()->assign('$x', $type->join(AbstractType::exactObject('Missing')));
        $state = self::analyse('if ($x instanceof A) { $y = $x; } else { $y = null; }', $initial, $domain);
        self::assertSame(['b', 'missing'], $state->typeOf('$y')->exactClasses());
    }

    #[Test]
    public function nominalPredicateDoesNotInventExactRuntimeClass(): void
    {
        $parsed = (new PhpParser())->parse('<?php class A {}');
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $index = NominalTypeIndex::fromBlock($parsed->ast);
        self::assertNotNull($index);
        $domain = new PhpTypeTransfer(predicates: new PredicateRefiner(new NominalPredicateRefinement($index)));
        $initial = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::Object_, Kind::Null_));
        $state = self::analyse('if ($x instanceof A) { $y = $x; } else { $y = null; }', $initial, $domain);
        self::assertNull($state->typeOf('$y')->exactClasses());
        self::assertTrue($state->typeOf('$y')->contains(Kind::Object_));
    }

    private static function analyse(string $source, ?TypeEnvironment $initial = null, ?PhpTypeTransfer $domain = null): TypeEnvironment
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $graph = ControlFlowBuilder::build($parsed->ast);
        self::assertNotNull($graph);
        $domain ??= new PhpTypeTransfer(new PhpExpressionTypes(static fn(NameNode $name): string => $name->name()));
        $states = DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $initial ?? TypeEnvironment::empty());
        self::assertNotNull($states);
        self::assertArrayHasKey($graph->exit, $states);

        return $states[$graph->exit];
    }
}
