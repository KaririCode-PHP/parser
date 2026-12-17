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
use KaririCode\Parser\Core\Semantic\PhpExpressionTypes;
use KaririCode\Parser\Core\Semantic\PhpTypeTransfer;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use PHPUnit\Framework\TestCase;

final class AliasAwareTypeUpdatesTest extends TestCase
{
    public function testStrongUpdateChangesEveryDefiniteAlias(): void
    {
        $state = self::analyse('$a = 1; $b =& $a; $c =& $b; $other = "x"; $b = false;');

        foreach (['$a', '$b', '$c'] as $name) {
            self::assertTrue($state->typeOf($name)->equivalent(AbstractType::of(Kind::False_)));
        }

        self::assertTrue($state->typeOf('$other')->equivalent(AbstractType::of(Kind::String_)));
    }

    public function testWeakUpdateAfterJoinRetainsOldAndNewTypes(): void
    {
        $state = self::analyse('$a = 1; $b = "x"; if ($flag) { $b =& $a; } $b = false;');
        self::assertTrue($state->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
        self::assertTrue($state->typeOf('$b')->equivalent(AbstractType::of(Kind::False_)));
    }

    public function testRebindDoesNotWriteToFormerAliases(): void
    {
        $state = self::analyse('$a = 1; $b =& $a; $c = "x"; $b =& $c; $b = false;');
        self::assertTrue($state->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->typeOf('$b')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->typeOf('$c')->equivalent(AbstractType::of(Kind::False_)));
    }

    public function testUnsetDetachesOnlyTheNamedSlot(): void
    {
        $state = self::analyse('$a = 1; $b =& $a; unset($b); $b = false;');
        self::assertTrue($state->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->typeOf('$b')->equivalent(AbstractType::of(Kind::False_)));
    }

    public function testConstructionPreservesKnownReferenceRelationships(): void
    {
        $state = self::analyse('$a = 1; $b =& $a; $b = new A();');
        self::assertSame('a', $state->typeOf('$a')->exactClass());
        self::assertSame('a', $state->typeOf('$b')->exactClass());
    }

    public function testGuardNarrowsDefiniteButNotPossibleAliases(): void
    {
        $type = AbstractType::of(Kind::Integer, Kind::Null_);
        $initial = TypeEnvironment::empty()->assign('$a', $type)->assign('$b', $type);
        $definite = $initial->bindReference('$b', '$a')->narrow('$b', AbstractType::of(Kind::Integer));
        self::assertNotNull($definite);
        self::assertTrue($definite->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer)));
        $possible = $initial->join($initial->bindReference('$b', '$a'))->narrow('$b', AbstractType::of(Kind::Integer));
        self::assertNotNull($possible);
        self::assertTrue($possible->typeOf('$a')->equivalent($type));
    }

    public function testLoopConvergesWithPossibleAliases(): void
    {
        $state = self::analyse('$a = 1; $b = "x"; while ($flag) { $b =& $a; } $b = false;');
        self::assertTrue($state->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
        self::assertTrue($state->typeOf('$b')->equivalent(AbstractType::of(Kind::False_)));
    }

    public function testUnknownEffectsStillQuarantineOptInAnalysis(): void
    {
        foreach (['mutate($a);', '$a =& $array[0];', 'unset($array[0]);', '$$name = 1;'] as $effect) {
            $state = self::analyse('$a = 1; $b =& $a; ' . $effect . ' $b = false;');
            self::assertTrue($state->hasUnknownAliases, $effect);
            self::assertTrue($state->typeOf('$b')->isUnknown(), $effect);
        }
    }

    public function testAliasPairBudgetFallsBackToQuarantine(): void
    {
        $state = TypeEnvironment::empty()->assign('$root', AbstractType::of(Kind::Integer));

        for ($i = 0; $i < 45; ++$i) {
            $state = $state->bindReference('$v' . $i, '$root');
        }

        self::assertTrue($state->hasUnknownAliases);
        self::assertTrue($state->typeOf('$root')->isUnknown());
    }

    public function testEquivalenceIncludesAliasRelationsEvenWithoutFacts(): void
    {
        $initial = TypeEnvironment::empty();
        $bound = $initial->bindReference('$a', '$b');
        self::assertFalse($initial->equivalent($bound));
        self::assertTrue($bound->equivalent($bound->withoutFacts()));
        self::assertTrue($initial->equivalent($bound->detachReference('$a')));
    }

    private static function analyse(string $source): TypeEnvironment
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $graph = ControlFlowBuilder::build($parsed->ast);
        self::assertNotNull($graph);
        $domain = new PhpTypeTransfer(
            expressions: new PhpExpressionTypes(static fn(NameNode $name): string => $name->name()),
            trackLocalReferences: true,
        );
        $states = DataFlowSolver::solve(graph: $graph, domain: $domain, initial: TypeEnvironment::empty());
        self::assertNotNull($states);
        self::assertArrayHasKey($graph->exit, $states);

        return $states[$graph->exit];
    }
}
