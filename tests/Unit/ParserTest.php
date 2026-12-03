<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\AST\Decl\ClassNode;
use KaririCode\Parser\AST\Decl\TraitAliasNode;
use KaririCode\Parser\AST\Decl\TraitPrecedenceNode;
use KaririCode\Parser\AST\Decl\TraitUseNode;
use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\AST\Stmt\EchoNode;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParserTest extends TestCase
{
    private PhpParser $parser;

    protected function setUp(): void
    {
        $this->parser = new PhpParser();
    }

    public function testParsesEmptyFile(): void
    {
        $result = $this->parser->parse('<?php', new ParseConfig(bind: false, typeCheck: false));

        self::assertFalse($result->hasErrors());
        self::assertInstanceOf(BlockNode::class, $result->ast);
    }

    public function testParsesSimpleExpression(): void
    {
        $result = $this->parser->parse('<?php $x = 1 + 2;', new ParseConfig(bind: false, typeCheck: false));

        self::assertFalse($result->hasErrors());
        self::assertInstanceOf(BlockNode::class, $result->ast);
        self::assertNotEmpty($result->ast->children());
    }

    public function testParsesIfStatement(): void
    {
        $result = $this->parser->parse('<?php if ($x) { echo 1; }', new ParseConfig(bind: false, typeCheck: false));

        self::assertFalse($result->hasErrors());
    }

    public function testParsesReturnStatement(): void
    {
        $result = $this->parser->parse('<?php return 42;', new ParseConfig(bind: false, typeCheck: false));

        self::assertFalse($result->hasErrors());
    }

    public function testPassTimingsRecorded(): void
    {
        $result = $this->parser->parse('<?php $x = 1;', new ParseConfig(bind: false, typeCheck: false));

        self::assertArrayHasKey('Lex', $result->passTimings);
        self::assertArrayHasKey('Parse', $result->passTimings);
    }

    public function testTraitAdaptationsAreKept(): void
    {
        $use = $this->traitUse('<?php class C { use A, B { A::hello insteadof B, D; B::hello as protected greet; world as final; \N\T::x as private; } }');

        self::assertSame(['A', 'B'], array_map(static fn(NameNode $name): string => $name->name(), self::names($use->traits())));
        [$precedence, $alias, $final, $visibility] = $use->adaptations();

        self::assertInstanceOf(TraitPrecedenceNode::class, $precedence);
        self::assertSame('A', self::nameOf($precedence->trait()));
        self::assertSame('hello', $precedence->method());
        self::assertSame(['B', 'D'], array_map(static fn(NameNode $name): string => $name->name(), self::names($precedence->insteadof())));
        self::assertCount(3, $precedence->children());

        self::assertInstanceOf(TraitAliasNode::class, $alias);
        self::assertSame(['B', 'hello', Visibility::Protected, false, 'greet'], [self::nameOf($alias->trait()), $alias->method(), $alias->visibility(), $alias->isFinal(), $alias->alias()]);
        self::assertCount(1, $alias->children());

        self::assertInstanceOf(TraitAliasNode::class, $final);
        self::assertSame([null, 'world', null, true, null], [$final->trait(), $final->method(), $final->visibility(), $final->isFinal(), $final->alias()]);
        self::assertSame([], $final->children());

        self::assertInstanceOf(TraitAliasNode::class, $visibility);
        self::assertSame(['\N\T', Visibility::Private, false, null], [self::nameOf($visibility->trait()), $visibility->visibility(), $visibility->isFinal(), $visibility->alias()]);
    }

    public function testAMalformedAdaptationBlockIsReportedAndLeft(): void
    {
        $result = $this->parser->parse('<?php class C { use A { { ; } public function f() {} }', new ParseConfig(bind: false, typeCheck: false));

        self::assertNotSame([], $result->diagnostics->errors());
        self::assertInstanceOf(BlockNode::class, $result->ast);
    }

    public function testTheEchoTagIsAnEchoStatement(): void
    {
        $result = $this->parser->parse('<p><?= $a, $b ?></p>', new ParseConfig(bind: false, typeCheck: false));

        self::assertSame([], $result->diagnostics->all());
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $echo = array_values(array_filter($result->ast->statements(), static fn(object $node): bool => $node instanceof EchoNode))[0] ?? null;
        self::assertInstanceOf(EchoNode::class, $echo);
        self::assertCount(2, $echo->expressions());
    }

    private function traitUse(string $source): TraitUseNode
    {
        $ast = $this->parser->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertInstanceOf(BlockNode::class, $ast);
        $class = $ast->statements()[0];
        self::assertInstanceOf(ClassNode::class, $class);
        $use = $class->members()[0];
        self::assertInstanceOf(TraitUseNode::class, $use);

        return $use;
    }

    private static function nameOf(?object $node): string
    {
        self::assertInstanceOf(NameNode::class, $node);

        return $node->name();
    }

    /**
     * @param list<object> $nodes
     * @return list<NameNode>
     */
    private static function names(array $nodes): array
    {
        foreach ($nodes as $node) {
            self::assertInstanceOf(NameNode::class, $node);
        }

        /** @var list<NameNode> $nodes */
        return $nodes;
    }

    /**
     * Hostile nesting gets one error and the rest of the source is skipped;
     * the levels above report only to the cascade.
     *
     * @return array<string, array{string}>
     */
    public static function deepNesting(): array
    {
        $levels = ErrorRecovery::MAX_DEPTH + 10;

        return [
            'blocks'      => ['<?php ' . str_repeat('{', $levels) . str_repeat('}', $levels)],
            'parentheses' => ['<?php $a = ' . str_repeat('(', $levels) . '1' . str_repeat(')', $levels) . ';'],
            'arrays'      => ['<?php $a = ' . str_repeat('[', $levels) . str_repeat(']', $levels) . ';'],
            'unary'       => ['<?php $a = ' . str_repeat('!', $levels) . '1;'],
            'if chains'   => ['<?php ' . str_repeat('if (1) ', $levels) . 'echo 1;'],
            // Zend's parser takes up to about 10,000 (php-src stack_limit_013);
            // past 1024 levels the tree itself exhausts the C stack PHP frees it on.
            'a run of tildes' => ['<?php $test = [' . str_repeat('~', 7676) . '1];'],
        ];
    }

    #[DataProvider('deepNesting')]
    public function testNestingDeeperThanTheLimitIsOneErrorNotACrash(string $source): void
    {
        $result = $this->parser->parse($source, new ParseConfig(bind: false, typeCheck: false));
        $errors = $result->diagnostics->errors();

        self::assertCount(1, $errors);
        self::assertSame(DiagnosticCode::NESTING_TOO_DEEP, $errors[0]->code);
        self::assertSame('Nesting deeper than 1024 levels; the rest of the source is skipped', $errors[0]->message);
        self::assertInstanceOf(BlockNode::class, $result->ast);
    }

    public function testNestingAtTheLimitParses(): void
    {
        $levels = ErrorRecovery::MAX_DEPTH - 2;
        $result = $this->parser->parse('<?php $a = ' . str_repeat('(', $levels) . '1' . str_repeat(')', $levels) . ';', new ParseConfig(bind: false, typeCheck: false));

        self::assertSame([], $result->diagnostics->all());
    }
}
