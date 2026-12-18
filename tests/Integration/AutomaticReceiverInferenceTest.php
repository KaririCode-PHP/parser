<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AutomaticReceiverInference;
use KaririCode\Parser\Core\Semantic\CallGraphBuilder;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\InterproceduralCallGraph;
use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AutomaticReceiverInferenceTest extends TestCase
{
    #[Test]
    public function importedAllocationAndLocalCopyResolveWithoutCallback(): void
    {
        $graph = self::graph('namespace Vendor { class A { public function work() {} } } namespace App { use Vendor\A as Alias; function run() { $x = new Alias(); $y = $x; $y->work(); } }');
        self::assertSame(['vendor\a::work'], $graph->calleesOf('app\run'));
    }

    #[Test]
    public function joinedReceiverAlternativesResolveAllOverrides(): void
    {
        $graph = self::graph('class A { public function work() {} } class B extends A { public function work() {} } function run(bool $flag) { if ($flag) { $x = new A(); } else { $x = new B(); } $x->work(); }');
        self::assertEqualsCanonicalizing(['a::work', 'b::work'], $graph->calleesOf('run'));
    }

    #[Test]
    public function predicateNarrowsReceiverAtEachCallSite(): void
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

    #[Test]
    public function finalTypedParameterIsExactButOpenClassIsNot(): void
    {
        $graph = self::graph('final class A { public function work() {} } class B { public function work() {} } function exact(A $x) { $x->work(); } function open(B $x) { $x->work(); } function nullable(?A $x) { if ($x !== null) { $x->work(); } }');
        self::assertSame(['a::work'], $graph->calleesOf('exact'));
        self::assertTrue($graph->hasUnresolved('open'));
        self::assertSame(['a::work'], $graph->calleesOf('nullable'));
    }

    #[Test]
    public function unknownEffectsAndConstructorsDoNotCertifyReceivers(): void
    {
        $graph = self::graph('class A { public function work() {} } class B { public function __construct() { unknown(); } public function work() {} } function unknownEffect() { $x = new A(); unknown($x); $x->work(); } function constructor() { $x = new B(); $x->work(); } function partial(bool $flag) { if ($flag) { $x = new A(); } $x->work(); }');
        foreach (['unknowneffect', 'constructor', 'partial'] as $name) {
            self::assertSame([], $graph->calleesOf($name));
            self::assertTrue($graph->hasUnresolved($name));
        }
    }

    #[Test]
    public function pointsToFactPreservesLocalObjectIdentity(): void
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

    #[Test]
    public function explicitOptInAndNestedOperandRestrictions(): void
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

    #[Test]
    public function methodReturnProjectionAndHeapReadFeedReceiverInference(): void
    {
        $graph = self::graph('class A { public function work() {} public function identity($x) { return $x; } } class Holder { public $value; } function run() { $x = new A(); $h = new Holder(); $h->value = $x; $y = $h->value; $z = $y->identity($x); $z->work(); }');
        self::assertSame(['a::identity', 'a::work'], $graph->calleesOf('run'));
    }

    #[Test]
    public function optionalImplicitNullableParametersAreNotCertified(): void
    {
        $graph = self::graph('final class A { public function work() {} } function optional(A $x = null) { $x->work(); }');
        self::assertSame([], $graph->calleesOf('optional'));
        self::assertTrue($graph->hasUnresolved('optional'));
    }

    #[Test]
    public function supportedConstructorFeedsReceiverDiscovery(): void
    {
        $graph = self::graph('class A { private int $x; public function __construct(int $x) { $this->x = $x; } public function work() {} } function run() { $x = new A(1); $x->work(); }');
        self::assertSame(['a::work'], $graph->calleesOf('run'));
    }

    #[Test]
    public function aReturnedOrAssignedCallIsAReceiverSite(): void
    {
        $graph = self::graph('class A { public function work() { return 1; } } function returned() { $x = new A(); return $x->work(); } function assigned() { $x = new A(); $y = $x->work(); }');

        self::assertSame(['a::work'], $graph->calleesOf('returned'));
        self::assertSame(['a::work'], $graph->calleesOf('assigned'));
    }

    #[Test]
    public function literalAndLocalArgumentsKeepTheReceiver(): void
    {
        $sixteen = \implode(', ', \range(1, 16));
        $graph   = self::graph("class A { public function work(...\$a) {} } function literals() { \$x = new A(); \$y = 1; \$x->work(1, 'a', \$y); } function sixteen() { \$x = new A(); \$x->work({$sixteen}); } function seventeen() { \$x = new A(); \$x->work({$sixteen}, 17); }");

        self::assertSame(['a::work'], $graph->calleesOf('literals'));
        self::assertSame(['a::work'], $graph->calleesOf('sixteen'));
        // Past sixteen arguments the call is not inspected.
        self::assertSame([], $graph->calleesOf('seventeen'));
        self::assertTrue($graph->hasUnresolved('seventeen'));
    }

    #[Test]
    public function argumentsThatMayRunCodeDropTheReceiver(): void
    {
        // A call or an interpolated operand may change $x before work() runs;
        // a heredoc is refused as conservatively as one that interpolates.
        $graph = self::graph("class A { public function work(\$v = null) {} } function call() { \$x = new A(); \$x->work(f()); } function heredoc() { \$x = new A(); \$x->work(<<<T\nt\nT); }");

        foreach (['call', 'heredoc'] as $name) {
            self::assertSame([], $graph->calleesOf($name), $name);
            self::assertTrue($graph->hasUnresolved($name), $name);
        }
    }

    #[Test]
    public function sixteenExactReceiverClassesAreKept(): void
    {
        $classes  = '';
        $branches = '';

        for ($i = 0; $i < 16; ++$i) {
            $classes  .= "class K{$i} { public function work() {} } ";
            // A boolean would be narrowed after its first test; an int is not.
            $branches .= $i === 0 ? '' : ($i === 1 ? ' if' : ' elseif') . " (\$k) { \$x = new K{$i}(); }";
        }

        $graph = self::graph($classes . "function run(int \$k) { \$x = new K0();{$branches} \$x->work(); }");

        self::assertCount(16, $graph->calleesOf('run'));
    }

    #[Test]
    public function onlyACallOnALocalOfExactClassesHasACell(): void
    {
        $classes = 'class A { public function work() { return $this; } } ';

        self::assertNotNull(self::cell($classes . 'function run() { $x = new A(); $x->work(); }'));

        foreach ([
            'nullsafe'        => 'function run() { $x = new A(); $x?->work(); }',
            'dynamic name'    => 'function run() { $x = new A(); $m = "work"; $x->$m(); }',
            'chained'         => 'function run() { $x = new A(); $x->work()->work(); }',
            'open object'     => 'function run(object $x) { $x->work(); }',
            'maybe null'      => 'function run(?A $x) { $x->work(); }',
            'reference alias' => 'function run() { $x = new A(); $y = &$x; $x->work(); }',
        ] as $case => $body) {
            self::assertNull(self::cell($classes . $body), $case);
        }
    }

    /** The cell of the last statement's method call in function run(). */
    private static function cell(string $source): ?HeapCell
    {
        $index = LexicalContextIndex::fromBlock(self::block($source));
        self::assertNotNull($index);
        $caller = $index->callables['run'];
        $facts  = (new AutomaticReceiverInference(NominalTypeIndex::fromLexicalIndex($index)))->analyse($caller);
        self::assertNotNull($facts);
        $body = $caller->node->body();
        self::assertInstanceOf(BlockNode::class, $body);
        $statements = $body->statements();
        $last       = $statements[\count($statements) - 1];
        self::assertInstanceOf(ExpressionStmtNode::class, $last);
        $call = $last->expression();
        $call = $call instanceof AssignNode ? $call->value() : $call;
        self::assertInstanceOf(MethodCallNode::class, $call);

        return $facts->cellOf($call);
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
