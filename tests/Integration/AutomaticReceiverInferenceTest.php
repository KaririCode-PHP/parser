<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Expr\MethodCallNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\AutomaticReceiverInference;
use KaririCode\Parser\Semantic\CallGraphBuilder;
use KaririCode\Parser\Semantic\InterproceduralCallGraph;
use KaririCode\Parser\Semantic\LexicalContextIndex;
use KaririCode\Parser\Semantic\NominalTypeIndex;
use PHPUnit\Framework\TestCase;

final class AutomaticReceiverInferenceTest extends TestCase
{
    public function testImportedAllocationAndLocalCopyResolveWithoutCallback(): void
    {
        $graph = self::graph('namespace Vendor { class A { public function work() {} } } namespace App { use Vendor\A as Alias; function run() { $x = new Alias(); $y = $x; $y->work(); } }');
        self::assertSame(['vendor\a::work'], $graph->calleesOf('app\run'));
    }

    public function testJoinedReceiverAlternativesResolveAllOverrides(): void
    {
        $graph = self::graph('class A { public function work() {} } class B extends A { public function work() {} } function run(bool $flag) { if ($flag) { $x = new A(); } else { $x = new B(); } $x->work(); }');
        self::assertEqualsCanonicalizing(['a::work', 'b::work'], $graph->calleesOf('run'));
    }

    public function testPredicateNarrowsReceiverAtEachCallSite(): void
    {
        $graph = self::graph('class A { public function work() {} } class B extends A { public function work() {} } function run(bool $flag) { if ($flag) { $x = new A(); } else { $x = new B(); } if ($x instanceof B) { $x->work(); } else { $x->work(); } }');
        $targets = [];

        foreach ($graph->sites['run'] as $site) {
            if ($site->node instanceof MethodCallNode) {
                $targets[] = $site->targets;
            }
        }

        self::assertSame([['b::work'], ['a::work']], $targets);
    }

    public function testFinalTypedParameterIsExactButOpenClassIsNot(): void
    {
        $graph = self::graph('final class A { public function work() {} } class B { public function work() {} } function exact(A $x) { $x->work(); } function open(B $x) { $x->work(); } function nullable(?A $x) { if ($x !== null) { $x->work(); } }');
        self::assertSame(['a::work'], $graph->calleesOf('exact'));
        self::assertTrue($graph->hasUnresolved('open'));
        self::assertSame(['a::work'], $graph->calleesOf('nullable'));
    }

    public function testUnknownEffectsAndConstructorsDoNotCertifyReceivers(): void
    {
        $graph = self::graph('class A { public function work() {} } class B { public function __construct() { unknown(); } public function work() {} } function unknownEffect() { $x = new A(); unknown($x); $x->work(); } function constructor() { $x = new B(); $x->work(); } function partial(bool $flag) { if ($flag) { $x = new A(); } $x->work(); }');
        foreach (['unknowneffect', 'constructor', 'partial'] as $name) {
            self::assertSame([], $graph->calleesOf($name));
            self::assertTrue($graph->hasUnresolved($name));
        }
    }

    public function testPointsToFactPreservesLocalObjectIdentity(): void
    {
        $unit = self::block('class A { public function work() {} } function run() { $x = new A(); $y = $x; $y->work(); }');
        $index = LexicalContextIndex::fromBlock($unit);
        self::assertNotNull($index);
        $caller = $index->callables['run'];
        $facts = (new AutomaticReceiverInference(NominalTypeIndex::fromLexicalIndex($index)))->analyse($caller);
        self::assertNotNull($facts);
        $body = $caller->node->body();
        self::assertInstanceOf(BlockNode::class, $body);
        $call = $body->statements()[2]->children()[0];
        self::assertInstanceOf(MethodCallNode::class, $call);
        $cell = $facts->cellOf($call);
        self::assertNotNull($cell);
        self::assertSame('a', $cell->type->exactClass());
        self::assertNotNull($cell->points->singletonRegion());
    }

    public function testExplicitOptInAndNestedOperandRestrictions(): void
    {
        $unit = self::block('class A { public function work() {} } function run() { $x = new A(); $x->work(); } function nested() { $x = new A(); unknown($x->work()); }');
        $default = CallGraphBuilder::fromUnit($unit);
        self::assertNotNull($default);
        self::assertSame([], $default->calleesOf('run'));
        $graph = CallGraphBuilder::fromUnit(unit: $unit, inferReceivers: true);
        self::assertNotNull($graph);
        self::assertSame(['a::work'], $graph->calleesOf('run'));
        self::assertSame([], $graph->calleesOf('nested'));
    }

    public function testMethodReturnProjectionAndHeapReadFeedReceiverInference(): void
    {
        $graph = self::graph('class A { public function work() {} public function identity($x) { return $x; } } class Holder { public $value; } function run() { $x = new A(); $h = new Holder(); $h->value = $x; $y = $h->value; $z = $y->identity($x); $z->work(); }');
        self::assertSame(['a::identity', 'a::work'], $graph->calleesOf('run'));
    }

    public function testOptionalImplicitNullableParametersAreNotCertified(): void
    {
        $graph = self::graph('final class A { public function work() {} } function optional(A $x = null) { $x->work(); }');
        self::assertSame([], $graph->calleesOf('optional'));
        self::assertTrue($graph->hasUnresolved('optional'));
    }

    public function testSupportedConstructorFeedsReceiverDiscovery(): void
    {
        $graph = self::graph('class A { private int $x; public function __construct(int $x) { $this->x = $x; } public function work() {} } function run() { $x = new A(1); $x->work(); }');
        self::assertSame(['a::work'], $graph->calleesOf('run'));
    }

    private static function graph(string $source): InterproceduralCallGraph
    {
        $graph = CallGraphBuilder::fromUnit(unit: self::block($source), inferReceivers: true);
        self::assertNotNull($graph);

        return $graph;
    }

    private static function block(string $source): BlockNode
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);

        return $parsed->ast;
    }
}
