<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\CallGraphBuilder;
use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LexicalContextIndexTest extends TestCase
{
    #[Test]
    public function separateImportTablesAndConstantCase(): void
    {
        $index = self::index('namespace App { use Vendor\{Model as Alias, function helper as Alias, const VALUE as Alias}; function run() {} }');
        $names = $index->callables['app\run']->lexical;
        self::assertNotNull($names);
        self::assertSame('vendor\model', $names->nominal()->resolve('ALIAS'));
        self::assertSame(['vendor\helper'], $names->functionCandidates('ALIAS'));
        self::assertSame(['Vendor\VALUE'], $names->constantCandidates('Alias'));
        self::assertSame(['App\alias', 'alias'], $names->constantCandidates('alias'));
        self::assertSame(['vendor\model\work'], $names->functionCandidates('Alias\Work'));
        self::assertSame(['Vendor\Model\VALUE'], $names->constantCandidates('Alias\VALUE'));
    }

    #[Test]
    public function namespaceFallbackAndExplicitNames(): void
    {
        $index = self::index('namespace App { function run() {} } namespace { function root() {} }');
        $names = $index->callables['app\run']->lexical;
        self::assertNotNull($names);
        self::assertSame(['app\work', 'work'], $names->functionCandidates('Work'));
        self::assertSame(['work'], $names->functionCandidates('\Work'));
        self::assertSame(['app\work'], $names->functionCandidates('namespace\Work'));
        self::assertSame(['app\part\work'], $names->functionCandidates('Part\Work'));
        $root = $index->callables['root']->lexical;
        self::assertNotNull($root);
        self::assertSame(['work'], $root->functionCandidates('Work'));
    }

    #[Test]
    public function importsAreSourceOrderedAndNamespaceSectionsAreIsolated(): void
    {
        $index = self::index('namespace App { function before() {} use Vendor\Model as M; function after() {} } namespace App { function separate() {} }');
        $before = $index->callables['app\before']->lexical;
        $after = $index->callables['app\after']->lexical;
        $separate = $index->callables['app\separate']->lexical;
        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertNotNull($separate);
        self::assertSame('app\m', $before->nominal()->resolve('M'));
        self::assertSame('vendor\model', $after->nominal()->resolve('M'));
        self::assertSame('app\m', $separate->nominal()->resolve('M'));
    }

    #[Test]
    public function methodLexicalScopeAndFinalCalledClassAreExtracted(): void
    {
        $unit = self::block('namespace App { class A { public function run() { \helper(); } } final class B extends A { public function other() {} } function helper() {} }');
        $index = LexicalContextIndex::fromBlock($unit);
        self::assertNotNull($index);
        $callable = $index->callables['app\a::run'];
        $body = $callable->node->body();
        self::assertInstanceOf(BlockNode::class, $body);
        $call = $body->statements()[0]->children()[0];
        self::assertInstanceOf(FunctionCallNode::class, $call);
        $scope = $index->scopeOf($call);
        self::assertNotNull($scope);
        self::assertSame('app\a', $scope->class);
        self::assertSame('app\a::run', $scope->callable);
        self::assertNull($scope->calledClass);
        self::assertSame('app\b', $index->callables['app\b::other']->context->calledClass);
        self::assertNull($index->callables['app\helper']->context->scope);
        self::assertTrue(NominalTypeIndex::fromLexicalIndex($index)->isSubtype('App\B', 'App\A'));
    }

    #[Test]
    public function graphConsumesUnitWithoutManualContextAndKeepsAmbiguousCalls(): void
    {
        $unit = self::block('namespace Vendor { function helper() {} class A { public static function work() {} } } namespace App { use function Vendor\helper as run; use Vendor\A as Base; function f() { run(); Base::work(); local(); } function local() {} final class B extends Base { public function call() { $this->inner(); } private function inner() { \Vendor\helper(); } } }');
        $graph = CallGraphBuilder::fromUnit($unit);
        self::assertNotNull($graph);
        self::assertSame(['vendor\helper', 'vendor\a::work'], $graph->calleesOf('app\f'));
        self::assertTrue($graph->hasUnresolved('app\f'));
        self::assertSame(['app\b::inner'], $graph->calleesOf('app\b::call'));
        self::assertSame(['vendor\helper'], $graph->calleesOf('app\b::inner'));
    }

    #[Test]
    public function unsupportedNestedScopesAreNotIncorrectlyAnnotated(): void
    {
        $unit = self::block('namespace App { function f() { $x = function () { \hidden(); }; if (true) { function nested() {} } } }');
        $index = LexicalContextIndex::fromBlock($unit);
        self::assertNotNull($index);
        self::assertSame(['app\f'], array_keys($index->callables));
        $section = $unit->statements()[0];
        self::assertInstanceOf(NamespaceNode::class, $section);
        self::assertNotNull($index->scopeOf($section));
        self::assertNull($index->scopeOf(self::block('function f() {}')));
    }

    #[Test]
    public function aSemicolonNamespaceIndexesWhatFollowsAsTheBracedForm(): void
    {
        $body = 'function before() { work(); } use Vendor\Model as M; class A {} final class B extends A { public function run() {} }';
        $marker = self::index('namespace App; ' . $body);
        $braced = self::index('namespace App { ' . $body . ' }');

        self::assertSame(['app\before', 'app\b::run'], array_keys($marker->callables));
        self::assertSame(array_keys($braced->callables), array_keys($marker->callables));
        self::assertSame(['app\a', 'app\b'], array_keys($marker->nominals));
        self::assertTrue(NominalTypeIndex::fromLexicalIndex($marker)->isSubtype('App\B', 'App\A'));
        $before = $marker->callables['app\before']->lexical;
        self::assertNotNull($before);
        self::assertSame(['app\work', 'work'], $before->functionCandidates('work'));
        self::assertSame('vendor\model', $marker->nominals['app\b']->context->resolve('M'));
    }

    #[Test]
    public function aSemicolonNamespaceEndsAtTheNextOne(): void
    {
        $unit = self::block('namespace One; use Vendor\Model as M; class A {} function f() {} namespace Two; class A {} function f() {}');
        $index = LexicalContextIndex::fromBlock($unit);

        self::assertNotNull($index);
        self::assertSame(['one\a', 'two\a'], array_keys($index->nominals));
        self::assertSame(['one\f', 'two\f'], array_keys($index->callables));
        self::assertSame('vendor\model', $index->nominals['one\a']->context->resolve('M'));
        self::assertSame('two\m', $index->nominals['two\a']->context->resolve('M'), 'an import ends with its namespace');
        self::assertSame('Two', $index->scopeOf($unit->statements()[4])?->names->namespace);
    }

    /** The trees are built by hand: PHP refuses a file with code after a braced namespace. */
    #[Test]
    public function aNamespaceWithItsOwnContentDoesNotReachWhatFollows(): void
    {
        $class = self::block('class A {}')->statements()[0];
        $empty = self::block('namespace App {}')->statements()[0];
        $filled = new NamespaceNode('App', self::block('class B {}')->statements(), Span::zero());

        self::assertSame(['a'], array_keys(LexicalContextIndex::fromBlock(new BlockNode([$empty, $class], Span::zero()))->nominals ?? []));
        self::assertSame(['app\b', 'a'], array_keys(LexicalContextIndex::fromBlock(new BlockNode([$filled, $class], Span::zero()))->nominals ?? []));
        self::assertSame(['a'], array_keys(NominalTypeIndex::fromBlock(new BlockNode([$empty, $class], Span::zero()))?->declarations() ?? []));
        self::assertSame(['app\b', 'a'], array_keys(NominalTypeIndex::fromBlock(new BlockNode([$filled, $class], Span::zero()))?->declarations() ?? []));
    }

    #[Test]
    public function aNameDeclaredTwiceAfterASemicolonNamespaceIsRejected(): void
    {
        self::assertNull(LexicalContextIndex::fromBlock(self::block('namespace App; class A {} class a {}')));
    }

    #[Test]
    public function duplicateAliasesAndDeclarationsAreRejected(): void
    {
        self::assertNull(LexicalContextIndex::fromBlock(self::block('use A as X; use B as x;')));
        self::assertNull(LexicalContextIndex::fromBlock(self::block('function a() {} function A() {}')));
        self::assertNull(LexicalContextIndex::fromBlock(self::block('class A {} class a {}')));
    }

    private static function index(string $source): LexicalContextIndex
    {
        $index = LexicalContextIndex::fromBlock(self::block($source));
        self::assertNotNull($index);

        return $index;
    }

    private static function block(string $source): BlockNode
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);

        return $parsed->ast;
    }
}
