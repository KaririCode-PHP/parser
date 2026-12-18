<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LexicalContextBoundaryContractsTest extends TestCase
{
    #[Test]
    public function importsAreSourceOrderedAndIsolatedByNamespace(): void
    {
        $index = self::index('<?php namespace A { function before() {} use function Vendor\run as work; function after() {} } namespace B { function other() {} }');
        $before = $index->callables['a\before']->lexical;
        $after = $index->callables['a\after']->lexical;
        $other = $index->callables['b\other']->lexical;
        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertNotNull($other);
        self::assertSame(['a\work', 'work'], $before->functionCandidates('work'));
        self::assertSame(['vendor\run'], $after->functionCandidates('WORK'));
        self::assertSame(['b\work', 'work'], $other->functionCandidates('work'));
    }

    #[Test]
    public function groupedImportsKeepSymbolCategoriesSeparate(): void
    {
        $index = self::index('<?php namespace A { use Vendor\{Thing as Alias, function run as Alias, const FLAG as Alias}; function task() {} }');
        $context = $index->callables['a\task']->lexical;
        self::assertNotNull($context);
        self::assertSame('vendor\thing', $context->nominal()->resolve('Alias'));
        self::assertSame(['vendor\run'], $context->functionCandidates('Alias'));
        self::assertSame(['Vendor\FLAG'], $context->constantCandidates('Alias'));
        self::assertSame(['A\alias', 'alias'], $context->constantCandidates('alias'));
    }

    #[Test]
    public function finalClassAndOrdinaryClassHaveDifferentCalledClassFacts(): void
    {
        $index = self::index('<?php namespace A { final class Exact { public function Run() {} } class Open { public function Run() {} } interface Contract { public function Run(); } }');
        self::assertCount(3, $index->nominals);
        self::assertCount(2, $index->callables);
        $exact = $index->callables['a\exact::run']->node;
        $open = $index->callables['a\open::run']->node;
        $exactScope = $index->scopeOf($exact);
        $openScope = $index->scopeOf($open);
        self::assertNotNull($exactScope);
        self::assertNotNull($openScope);
        self::assertSame('a\exact', $exactScope->class);
        self::assertSame('a\exact', $exactScope->calledClass);
        self::assertSame('a\exact::run', $exactScope->callable);
        self::assertSame('a\open', $openScope->class);
        self::assertNull($openScope->calledClass);
        self::assertSame('a\open::run', $openScope->callable);
        self::assertArrayNotHasKey('a\contract::run', $index->callables);
    }

    #[Test]
    public function nestedFunctionIsNotIndexedAsUnconditionalDeclaration(): void
    {
        $index = self::index('<?php function outer() { function inner() {} }');
        self::assertSame(['outer'], array_keys($index->callables));
        $outer = $index->callables['outer']->node;
        $body = $outer->body();
        self::assertInstanceOf(BlockNode::class, $body);
        $inner = $body->statements()[0];
        self::assertInstanceOf(FunctionNode::class, $inner);
        self::assertNull($index->scopeOf($inner));
        $scope = $index->scopeOf($body);
        self::assertNotNull($scope);
        self::assertSame('outer', $scope->callable);
        self::assertNull($index->scopeOf(new BlockNode([], Span::zero())));
    }

    #[Test]
    public function repeatedAstIdentityIsRejected(): void
    {
        $node = self::block('<?php echo 1;')->statements()[0];
        self::assertNull(LexicalContextIndex::fromBlock(new BlockNode([$node, $node], Span::zero())));
    }

    private static function index(string $source): LexicalContextIndex
    {
        $index = LexicalContextIndex::fromBlock(self::block($source));
        self::assertNotNull($index);

        return $index;
    }

    private static function block(string $source): BlockNode
    {
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $result->ast);

        return $result->ast;
    }
}
