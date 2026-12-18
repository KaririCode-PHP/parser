<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\CallGraphBuilder;
use KaririCode\Parser\Core\Semantic\CallGraphCallable;
use KaririCode\Parser\Core\Semantic\InterproceduralCallGraph;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InterproceduralCallGraphTest extends TestCase
{
    #[Test]
    public function directDependenciesAndUnknownSites(): void
    {
        $graph = self::graph('function a() { \b(); \b(); \missing(); } function b() { \c(); } function c() {}');
        self::assertSame(['b'], $graph->calleesOf('a'));
        self::assertSame(['a'], $graph->callersOf('b'));
        self::assertSame(['c'], $graph->calleesOf('b'));
        self::assertCount(3, $graph->sites['a']);
        self::assertTrue($graph->hasUnresolved('a'));
        self::assertFalse($graph->hasUnresolved('b'));
    }

    #[Test]
    public function stronglyConnectedComponentsAndSelfRecursion(): void
    {
        $graph = self::graph('function a() { \b(); } function b() { \a(); \leaf(); } function selfCycle() { \selfCycle(); } function leaf() {}');
        $components = $graph->stronglyConnectedComponents();

        foreach ($components as &$component) {
            sort($component);
        }
        unset($component);
        self::assertContains(['a', 'b'], $components);
        self::assertContains(['selfcycle'], $components);
        self::assertContains(['leaf'], $components);
        self::assertTrue($graph->isRecursive('a'));
        self::assertTrue($graph->isRecursive('selfcycle'));
        self::assertFalse($graph->isRecursive('leaf'));
    }

    #[Test]
    public function openWorldReceiverIsNotGuessedAndFinalReceiverIsResolved(): void
    {
        $classes = 'class A { public function run() { $this->work(); } public function work() {} } final class B { public function run() { $this->work(); } private function work() {} }';
        $graph = self::graph('', $classes);
        self::assertTrue($graph->hasUnresolved('a::run'));
        self::assertSame([], $graph->calleesOf('a::run'));
        self::assertSame(['b::work'], $graph->calleesOf('b::run'));
        self::assertFalse($graph->hasUnresolved('b::run'));
    }

    #[Test]
    public function certifiedPolymorphicReceiverPreservesEveryTarget(): void
    {
        $classes = 'class A { public function work() {} } class B extends A { public function work() {} }';
        $index = NominalTypeIndex::fromBlock(self::block($classes));
        self::assertNotNull($index);
        $functions = self::functions('function run($x) { $x->work(); }');
        $graph = CallGraphBuilder::build(functions: $functions, nominal: $index, receiverProof: static fn(MethodCallNode $call, CallGraphCallable $caller): AbstractType => AbstractType::exactObject('A')->join(AbstractType::exactObject('B')));
        self::assertNotNull($graph);
        self::assertEqualsCanonicalizing(['a::work', 'b::work'], $graph->calleesOf('run'));
        self::assertFalse($graph->hasUnresolved('run'));
        $unknown = CallGraphBuilder::build(functions: $functions, nominal: $index, receiverProof: static fn(MethodCallNode $call, CallGraphCallable $caller): AbstractType => AbstractType::exactObject('A')->join(AbstractType::exactObject('Missing')));
        self::assertNotNull($unknown);
        self::assertTrue($unknown->hasUnresolved('run'));
        self::assertSame([], $unknown->calleesOf('run'));
    }

    #[Test]
    public function staticLexicalImportsAndLateStaticBinding(): void
    {
        $classes = 'namespace Model { class A { public static function work() {} } } namespace App { use Model\A as Base; final class B extends Base { public static function run() { parent::work(); static::own(); Base::work(); } public static function own() {} } }';
        $graph = self::graph('', $classes);
        self::assertSame(['model\a::work', 'app\b::own'], $graph->calleesOf('app\b::run'));
        self::assertFalse($graph->hasUnresolved('app\b::run'));
    }

    #[Test]
    public function nestedScopesAndDynamicCallsStayUnresolved(): void
    {
        $graph = self::graph('function a($f) { $f(); $x = function () { \b(); }; new Unknown(); } function b() {}');
        self::assertTrue($graph->hasUnresolved('a'));
        self::assertSame([], $graph->calleesOf('a'));
        self::assertCount(3, $graph->sites['a']);
    }

    #[Test]
    public function budgetExhaustionReturnsNoPartialGraph(): void
    {
        $source = 'function a() { ' . str_repeat('\a(); ', 1025) . '}';
        self::assertNull(CallGraphBuilder::build(self::functions($source)));
    }

    private static function graph(string $functions, string $classes = ''): InterproceduralCallGraph
    {
        $index = NominalTypeIndex::fromBlock(self::block($classes));
        self::assertNotNull($index);
        $graph = CallGraphBuilder::build(self::functions($functions), $index);
        self::assertNotNull($graph);

        return $graph;
    }

    /** @return array<string, FunctionNode> */
    private static function functions(string $source): array
    {
        $functions = [];

        foreach (self::block($source)->statements() as $node) {
            self::assertInstanceOf(FunctionNode::class, $node);
            $functions[strtolower($node->name())] = $node;
        }

        return $functions;
    }

    private static function block(string $source): BlockNode
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);

        return $parsed->ast;
    }
}
