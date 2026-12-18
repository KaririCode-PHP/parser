<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Stmt;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Core\Optimization\AstCache;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PhpParserBoundaryContractsTest extends TestCase
{
    #[Test]
    public function cacheDoesNotBypassResourceBudgetOrCacheFailedSyntax(): void
    {
        $cache = new AstCache();
        $parser = new PhpParser(cache: $cache);
        $source = '<?php echo 1;';
        $optimized = new ParseConfig(bind: false, typeCheck: false, optimize: true);
        $first = $parser->parse($source, $optimized);
        self::assertFalse($first->hasErrors());
        self::assertNotNull($first->ast);
        self::assertTrue($cache->has($source));
        self::assertSame($first->ast, $parser->parse($source, $optimized)->ast);
        $limited = new ParseConfig(bind: false, typeCheck: false, optimize: true, limits: new ResourceLimits(maxSourceBytes: 1));
        $failed = $parser->parse($source, $limited);
        self::assertNull($failed->ast);
        self::assertTrue($failed->hasErrors());
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $failed->diagnostics->errors()[0]->code);
        $invalid = '<?php )';
        self::assertTrue($parser->parse($invalid, $optimized)->hasErrors());
        self::assertFalse($cache->has($invalid));
        $again = $parser->parse($source, $optimized);
        self::assertFalse($again->hasErrors());
        self::assertSame($first->ast, $again->ast);
    }

    #[Test]
    public function alternativeIfTerminatorsDoNotConsumeFollowingStatement(): void
    {
        $block = self::block('<?php if ($a): elseif ($b): echo 1; else: echo 2; endif; echo 3;');
        self::assertCount(2, $block->statements());
        [$if, $after] = $block->statements();
        self::assertInstanceOf(Stmt\IfNode::class, $if);
        self::assertInstanceOf(Stmt\EchoNode::class, $after);
        $then = $if->thenBranch();
        self::assertInstanceOf(Stmt\BlockNode::class, $then);
        self::assertSame([], $then->statements());
        self::assertTrue($then->attribute('alternativeSyntax'));
        self::assertCount(1, $if->elseIfClauses());
        $clause = $if->elseIfClauses()[0];
        self::assertInstanceOf(Stmt\IfNode::class, $clause);
        self::assertNull($clause->elseBranch());
        self::assertInstanceOf(Stmt\BlockNode::class, $if->elseBranch());
        self::assertLessThanOrEqual($after->span()->start->offset, $if->span()->end->offset);
    }

    #[Test]
    public function declareEmptyBodiesRemainDistinctFromDirectiveStatements(): void
    {
        $block = self::block('<?php declare(ticks=1); declare(ticks=2) {} declare(ticks=3): enddeclare;');
        self::assertCount(3, $block->statements());
        foreach ($block->statements() as $index => $statement) {
            self::assertInstanceOf(Stmt\DeclareNode::class, $statement);
            self::assertSame(['ticks'], array_keys($statement->directives()));
            self::assertSame([], $statement->statements());
            self::assertSame($index !== 0, $statement->hasBody());
        }
    }

    #[Test]
    public function staticDeclarationsPreserveOptionalInitializers(): void
    {
        $block = self::block('<?php static $a, $b = 1;');
        self::assertCount(1, $block->statements());
        $statement = $block->statements()[0];
        self::assertInstanceOf(Stmt\StaticVarNode::class, $statement);
        self::assertCount(2, $statement->children());
        [$first, $second] = $statement->children();
        self::assertInstanceOf(Stmt\StaticVariableNode::class, $first);
        self::assertInstanceOf(Stmt\StaticVariableNode::class, $second);
        self::assertSame('$a', $first->variable()->name());
        self::assertNull($first->default_());
        self::assertSame('$b', $second->variable()->name());
        self::assertNotNull($second->default_());
    }

    #[Test]
    public function emptyBracedNamespaceAndUnbracedMarkerRemainDistinct(): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false);
        $marker = self::block('<?php namespace App; echo 1;', $parser, $config)->statements();
        self::assertCount(2, $marker);
        self::assertInstanceOf(NamespaceNode::class, $marker[0]);
        self::assertSame('App', $marker[0]->name());
        self::assertNotTrue($marker[0]->attribute('bracedNamespace'));
        $braced = self::block('<?php namespace App {} namespace {}', $parser, $config)->statements();
        self::assertCount(2, $braced);
        foreach ($braced as $section) {
            self::assertInstanceOf(NamespaceNode::class, $section);
            self::assertTrue($section->attribute('bracedNamespace'));
            self::assertSame([], $section->statements());
        }
        $global = $braced[1];
        self::assertInstanceOf(NamespaceNode::class, $global);
        self::assertNull($global->name());
    }

    #[Test]
    public function declareTrailingCommaProducesParseDiagnostic(): void
    {
        $result = (new PhpParser())->parse('<?php declare(ticks=1,); echo 2;', new ParseConfig(bind: false, typeCheck: false));
        self::assertTrue($result->hasErrors());
        $errors = $result->diagnostics->errors();
        self::assertSame(DiagnosticCode::UNEXPECTED_TOKEN, $errors[0]->code);
        self::assertSame(PassKind::Parse, $errors[0]->pass);
        self::assertSame('Trailing comma is not allowed in declare()', $errors[0]->message);
        self::assertInstanceOf(Stmt\BlockNode::class, $result->ast);
        self::assertCount(2, $result->ast->statements());
        self::assertInstanceOf(Stmt\EchoNode::class, $result->ast->statements()[1]);
    }

    #[Test]
    public function sequentialParsingKeepsDiagnosticsAndRecoveryIsolated(): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false);
        $invalid = $parser->parse('<?php declare(ticks=1,); echo 2;', $config);
        self::assertTrue($invalid->hasErrors());
        $errors = $invalid->diagnostics->all();
        $limited = $parser->parse('<?php echo 1;', new ParseConfig(bind: false, typeCheck: false, limits: new ResourceLimits(maxSourceBytes: 1)));
        self::assertNull($limited->ast);
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $limited->diagnostics->errors()[0]->code);
        $clean = $parser->parse('<?php echo 3;', $config);
        self::assertFalse($clean->hasErrors());
        self::assertTrue($clean->diagnostics->isEmpty());
        self::assertInstanceOf(Stmt\BlockNode::class, $clean->ast);
        self::assertCount(1, $clean->ast->statements());
        self::assertInstanceOf(Stmt\EchoNode::class, $clean->ast->statements()[0]);
        self::assertNotSame($invalid->diagnostics, $clean->diagnostics);
        self::assertNotSame($limited->diagnostics, $clean->diagnostics);
        self::assertSame($errors, $invalid->diagnostics->all());
        self::assertTrue($limited->hasErrors());
    }

    #[Test]
    public function sequentialSemanticPassesDoNotLeakPreviousDiagnostics(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $config = new ParseConfig();
        $invalid = $parser->parse('<?php class A { public readonly int $x { get => 1; } }', $config);
        self::assertSame(DiagnosticCode::READONLY_WITH_HOOK, $invalid->diagnostics->errors()[0]->code);
        $clean = $parser->parse('<?php interface A { public int $x { get; } }', $config);
        self::assertTrue($clean->diagnostics->isEmpty());
        self::assertArrayHasKey(PassKind::Bind->name, $clean->passTimings);
        self::assertArrayHasKey(PassKind::TypeCheck->name, $clean->passTimings);
        $syntaxOnly = $parser->parse('<?php class A { public readonly int $x { get => 1; } }', new ParseConfig(bind: false, typeCheck: false));
        self::assertTrue($syntaxOnly->diagnostics->isEmpty());
        self::assertArrayNotHasKey(PassKind::Bind->name, $syntaxOnly->passTimings);
        self::assertArrayNotHasKey(PassKind::TypeCheck->name, $syntaxOnly->passTimings);
        self::assertSame(DiagnosticCode::READONLY_WITH_HOOK, $invalid->diagnostics->errors()[0]->code);
    }

    private static function block(string $source, ?PhpParser $parser = null, ?ParseConfig $config = null): Stmt\BlockNode
    {
        $result = ($parser ?? new PhpParser())->parse($source, $config ?? new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors(), $source);
        self::assertInstanceOf(Stmt\BlockNode::class, $result->ast);

        return $result->ast;
    }
}
