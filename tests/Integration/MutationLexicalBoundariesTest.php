<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\InferredFunctionIndex;
use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
use KaririCode\Parser\Core\Semantic\LexicalNameContext;
use KaririCode\Parser\Core\Semantic\LocalAliasRelations;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationLexicalBoundariesTest extends TestCase
{
    #[Test]
    public function mixedImportBudgetCountsAllThreeTables(): void
    {
        $context = new LexicalNameContext('App');
        $kinds = ['class', 'function', 'const'];

        for ($i = 0; $i < 256; ++$i) {
            $next = $context->withImport(new UseNode(name: '\Vendor\Name' . $i, alias: null, type: $kinds[$i % 3], nodeSpan: Span::zero()));
            self::assertNotNull($next, 'import ' . $i);
            $context = $next;
        }

        self::assertSame('vendor\name0', $context->nominal()->resolve('NAME0'));
        self::assertSame(['vendor\name1'], $context->functionCandidates('NAME1'));
        self::assertSame(['Vendor\Name2'], $context->constantCandidates('Name2'));
        self::assertNull($context->withImport(new UseNode(name: 'Overflow', alias: null, type: 'class', nodeSpan: Span::zero())));
    }

    #[Test]
    public function lexicalNamesPreserveQualifiedSuffixAndCaseRules(): void
    {
        $context = (new LexicalNameContext('App'))->withImport(new UseNode(name: '\Vendor\Package', alias: 'Alias', type: 'class', nodeSpan: Span::zero()));
        self::assertNotNull($context);
        self::assertSame(['vendor\package\sub\run'], $context->functionCandidates('Alias\Sub\Run'));
        self::assertSame(['Vendor\Package\Sub\VALUE'], $context->constantCandidates('Alias\Sub\VALUE'));
        self::assertSame(['app\run'], $context->functionCandidates('NAMESPACE\Run'));
        self::assertSame(['App\VALUE'], $context->constantCandidates('NAMESPACE\VALUE'));
        self::assertSame([], $context->functionCandidates(''));
        self::assertSame([], $context->constantCandidates('\\'));
        self::assertNull($context->withImport(new UseNode(name: 'X', alias: 'aLiAs', type: 'class', nodeSpan: Span::zero())));
        self::assertNull($context->withImport(new UseNode(name: 'X', alias: '', type: 'class', nodeSpan: Span::zero())));
        self::assertNull($context->withImport(new UseNode(name: '', alias: 'X', type: 'class', nodeSpan: Span::zero())));
        self::assertNull($context->withImport(new UseNode(name: 'X', alias: 'X', type: 'unknown', nodeSpan: Span::zero())));
    }

    #[Test]
    public function exactDeclarationBudgetsAndMixedCaseMethodKeys(): void
    {
        $functions = '';
        $classes = '';

        for ($i = 0; $i < 256; ++$i) {
            $functions .= 'function f' . $i . '() {} ';
            $classes .= 'class C' . $i . ' {} ';
        }

        $unit = self::block($functions);
        self::assertNotNull(InferredFunctionIndex::fromGlobalBlock($unit));
        $index = LexicalContextIndex::fromBlock($unit);
        self::assertNotNull($index);
        self::assertCount(256, $index->callables);
        $overflow = self::block($functions . 'function overflow() {}');
        self::assertNull(InferredFunctionIndex::fromGlobalBlock($overflow));
        self::assertNull(LexicalContextIndex::fromBlock($overflow));
        $index = LexicalContextIndex::fromBlock(self::block($classes));
        self::assertNotNull($index);
        self::assertCount(256, $index->nominals);
        self::assertNull(LexicalContextIndex::fromBlock(self::block($classes . 'class Overflow {}')));
        $index = LexicalContextIndex::fromBlock(self::block('class Service { public function RuN() {} }'));
        self::assertNotNull($index);
        self::assertSame(['service::run'], array_keys($index->callables));
    }

    #[Test]
    public function lexicalIndexRejectsReusedAstIdentity(): void
    {
        $node = new VariableNode('$x', Span::zero());
        self::assertNull(LexicalContextIndex::fromBlock(new BlockNode([$node, $node], Span::zero())));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function aliasOperations(): iterable
    {
        foreach (['mustAlias', 'mayAlias', 'bind'] as $operation) {
            yield $operation . ' left' => [$operation, true];
            yield $operation . ' right' => [$operation, false];
        }
        foreach (['detach', 'affectedByWrite', 'definiteWriteTargets'] as $operation) {
            yield $operation => [$operation, true];
        }
    }

    #[DataProvider('aliasOperations')]
    #[Test]
    public function aliasOperationsRejectInvalidSlots(string $operation, bool $left): void
    {
        $aliases = LocalAliasRelations::empty();
        $this->expectException(\InvalidArgumentException::class);

        match ($operation) {
            'mustAlias' => $aliases->mustAlias($left ? 'invalid' : '$x', $left ? '$x' : 'invalid'),
            'mayAlias' => $aliases->mayAlias($left ? 'invalid' : '$x', $left ? '$x' : 'invalid'),
            'bind' => $aliases->bind($left ? 'invalid' : '$x', $left ? '$x' : 'invalid'),
            'detach' => $aliases->detach('invalid'),
            'affectedByWrite' => $aliases->affectedByWrite('invalid'),
            'definiteWriteTargets' => $aliases->definiteWriteTargets('invalid'),
            default => throw new \LogicException('Unknown test operation'),
        };
    }

    private static function block(string $source): BlockNode
    {
        $result = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($result->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $result->ast);

        return $result->ast;
    }
}
