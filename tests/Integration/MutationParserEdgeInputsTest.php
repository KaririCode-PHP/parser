<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\AST\Stmt\GotoNode;
use KaririCode\Parser\Core\AST\Stmt\IfNode;
use KaririCode\Parser\Core\AST\Stmt\LabelNode;
use KaririCode\Parser\Core\AST\Stmt\StaticVarNode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Tests\CanonicalTree;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Parser behaviours that only slow tests reached, or none: which errors a
 * target version reports and whether they stand as primary errors, the
 * cascade window, statement lookahead on both cursors, the statement spans
 * at the end of a source. The full gate left their PhpParser.php mutants
 * escaped, or skipped behind tests that run past Infection's five-second
 * timeout (docs/quality/mutation-undecided-record-4676ef0.md).
 */
final class MutationParserEdgeInputsTest extends TestCase
{
    #[Test]
    public function aTargetVersionErrorStandsAsAPrimaryErrorAfterASyntaxError(): void
    {
        self::assertSame(
            ["Expected expression, got '' (Eof) @12-12", 'Void cast requires PHP 8.5 @6-12'],
            self::diagnostics(self::parse('<?php (void)', PhpVersion::Php84)),
        );
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function writesOnlyPhp86Rejects(): iterable
    {
        yield 'method call' => ['<?php function &f($a) { return $a?->b(); }', ['Cannot take reference of a nullsafe chain @31-39']];
        yield 'property fetch' => ['<?php function &f($a) { return $a?->b; }', ['Cannot take reference of a nullsafe chain @31-37']];
        yield 'after a syntax error' => [
            '<?php function &f($a) { return $a?->b(); } $x = ;',
            ["Expected expression, got ';' (Semicolon) @48-49", 'Cannot take reference of a nullsafe chain @31-39'],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('writesOnlyPhp86Rejects')]
    #[Test]
    public function php86ReportsTheWritesOnlyItRejects(string $source, array $expected): void
    {
        self::assertSame($expected, self::diagnostics(self::parse($source, PhpVersion::Php86)));
    }

    #[Test]
    public function anInterpolatedResponseHeaderIsDeprecatedTwice(): void
    {
        self::assertSame(
            [
                'Using ${var} in strings is deprecated, use {$var} instead @12-35',
                'The predefined locally scoped $http_response_header variable is deprecated, call http_get_last_response_headers() instead @12-35',
            ],
            self::diagnostics(self::parse('<?php echo "${http_response_header}";', PhpVersion::Php86)),
        );
    }

    /** @return iterable<string, array{string, PhpVersion, bool, list<string>}> */
    public static function readonlyDefaults(): iterable
    {
        $class    = '<?php readonly class C { public int $x = 1; }';
        $property = '<?php class C { public readonly int $x = 1; }';
        // With the semantic passes, Zend's own error, where Zend raises it.
        yield 'readonly class, PHP 8.4' => [$class, PhpVersion::Php84, true, ['Readonly property C::$x cannot have default value @25-42']];
        yield 'readonly property, PHP 8.4' => [$property, PhpVersion::Php84, true, ['Readonly property C::$x cannot have default value @16-42']];
        yield 'readonly property, PHP 8.5, semantic' => [$property, PhpVersion::Php85, true, ['Readonly property C::$x cannot have default value @16-42']];
        // Unbudgeted and without semantic passes, PHP 8.5's rules run only
        // when the syntax pass noted a construct they report.
        yield 'readonly class, PHP 8.4, alone' => [$class, PhpVersion::Php84, false, ['Readonly class property default requires PHP 8.6 @25-42']];
        yield 'readonly class, PHP 8.5' => [$class, PhpVersion::Php85, false, ['Readonly class property default requires PHP 8.6 @25-42']];
        yield 'readonly property, PHP 8.5' => [$property, PhpVersion::Php85, false, ['Readonly property default requires PHP 8.6 @16-42']];
    }

    /** @param list<string> $expected */
    #[DataProvider('readonlyDefaults')]
    #[Test]
    public function aReadonlyDefaultIsReportedBelowPhp86(string $source, PhpVersion $target, bool $semantic, array $expected): void
    {
        self::assertSame($expected, self::diagnostics(self::parse($source, $target, $semantic)));
        self::assertSame([], self::diagnostics(self::parse($source, PhpVersion::Php86)));
    }

    #[Test]
    public function aVoidCastIsRejectedInsideUnset(): void
    {
        self::assertSame(
            [
                "Unexpected '(void)' (CastVoid) in expression @12-18",
                "(cascade) Expected 'RightParen', got 'Identifier' @19-20",
                "(cascade) Expected Semicolon, got 'f' @19-20",
                '(cascade) Cannot unset this expression @12-18',
            ],
            self::diagnostics(self::parse('<?php unset((void) f());', PhpVersion::Php86)),
        );
    }

    #[Test]
    public function theExpressionsOfAForClauseNeedCommas(): void
    {
        self::assertSame(
            [
                "Expected 'Semicolon', got 'Variable' @14-16",
                "(cascade) Expected expression, got ';' (Semicolon) @17-18",
                "(cascade) Expected 'RightParen', got 'Semicolon' @17-18",
                "(cascade) Unexpected ')' @18-19",
            ],
            self::diagnostics(self::parse('<?php for ($a $b;;) {}', PhpVersion::Php86)),
        );
    }

    #[Test]
    public function theCascadeWindowOfAStrayDelimiterSpansTenTokens(): void
    {
        // `else` is the ninth token consumed after the stray `)`.
        self::assertSame(
            ["Unexpected ')' @6-7", "(cascade) Unexpected 'else' (KwElse) in expression @26-30", "(cascade) Expected Semicolon, got '{' @31-32"],
            self::diagnostics(self::parse('<?php ) { $this->set(); } else {}', PhpVersion::Php86)),
        );
        // The second `;` is the eleventh: the window has closed.
        self::assertSame(
            ["Unexpected ')' @6-7", "Expected expression, got ';' (Semicolon) @29-30"],
            self::diagnostics(self::parse('<?php ) $x; $x; $x; $x; $y = ;', PhpVersion::Php86)),
        );
    }

    #[Test]
    public function statementSpansEndWhereTheSourceDoes(): void
    {
        $if = self::parse('<?php if (1) ', PhpVersion::Php86)->ast;
        self::assertInstanceOf(BlockNode::class, $if);
        self::assertInstanceOf(IfNode::class, $if->statements()[0]);
        self::assertSame([6, 12], self::extent($if));
        self::assertSame([6, 12], self::extent($if->statements()[0]));

        $block = self::parse('<?php $a {$b ', PhpVersion::Php86)->ast;
        self::assertInstanceOf(BlockNode::class, $block);
        self::assertCount(2, $block->statements());
        self::assertSame([6, 13], self::extent($block));
        self::assertSame([9, 13], self::extent($block->statements()[1]));
    }

    #[Test]
    public function aParseItsBudgetAbortsLeavesNoNotesToTheNextParse(): void
    {
        // A write only PHP 8.6 rejects and a deprecated interpolation, then
        // statements to abort in: every token limit aborts the parse at a
        // different point, one of them after both notes were taken.
        $noted = '<?php function &f($a) { return $a?->b(); } echo "${x}"; $x = 1; $y = 2; $z = 3;';
        $clean = '<?php $w = 4;';
        $parser = new PhpParser();
        $leaks = [];
        for ($tokens = 1; $tokens <= 40; ++$tokens) {
            $aborted = $parser->parse($noted, new ParseConfig(bind: false, typeCheck: false, limits: new ResourceLimits(maxTokens: $tokens)));
            $next = self::diagnostics($parser->parse($clean, new ParseConfig(bind: false, typeCheck: false)));
            if ($aborted->ast === null && $next !== []) {
                $leaks[$tokens] = $next;
            }
        }

        self::assertSame([], $leaks);
    }

    #[Test]
    public function aCommentBeforeACloseTagIsNoStatement(): void
    {
        $result = self::parse('<?php /* c */ ?>', PhpVersion::Php86);
        self::assertInstanceOf(BlockNode::class, $result->ast);
        self::assertSame([], $result->ast->statements());
        self::assertSame([], self::diagnostics($result));
    }

    /** @return iterable<string, array{string, callable(Node): bool}> */
    public static function lookaheadStatements(): iterable
    {
        yield 'static variable' => ['<?php function f() { static $x = 1; }', static fn(Node $s): bool => $s instanceof FunctionNode
            && $s->body() instanceof BlockNode && ($s->body()->statements()[0] ?? null) instanceof StaticVarNode];
        yield 'label' => ['<?php a: goto a;', static fn(Node $s): bool => $s instanceof LabelNode];
        yield 'readonly class' => ['<?php readonly class C {}', static fn(Node $s): bool => $s instanceof ClassNode && $s->isReadonly()];
        yield 'readonly final class' => ['<?php readonly final class C {}', static fn(Node $s): bool => $s instanceof ClassNode && $s->isReadonly() && $s->isFinal()];
        yield 'namespace-relative call' => ['<?php namespace\f();', static fn(Node $s): bool => $s instanceof ExpressionStmtNode && $s->expression() instanceof FunctionCallNode];
    }

    /** @param callable(Node): bool $expected */
    #[DataProvider('lookaheadStatements')]
    #[Test]
    public function aStatementChosenByItsSecondTokenParsesAlikeOnBothCursors(string $source, callable $expected): void
    {
        $indexed = self::parse($source, PhpVersion::Php86);
        $streamed = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false, limits: new ResourceLimits()));
        self::assertSame([], self::diagnostics($indexed));
        self::assertInstanceOf(BlockNode::class, $indexed->ast);
        self::assertTrue($expected($indexed->ast->statements()[0]), $source);
        self::assertSame(CanonicalTree::of([$indexed->ast, $indexed->diagnostics->all()]), CanonicalTree::of([$streamed->ast, $streamed->diagnostics->all()]));
        if ($source === '<?php a: goto a;') {
            self::assertInstanceOf(GotoNode::class, $indexed->ast->statements()[1]);
        }
    }

    private static function parse(string $source, PhpVersion $target, bool $semantic = false): ParseResult
    {
        $parser = $semantic ? new PhpParser(new NameBinder(), new PhpTypeChecker()) : new PhpParser();

        return $parser->parse($source, new ParseConfig(bind: $semantic, typeCheck: $semantic, targetVersion: $target));
    }

    /** @return list<string> each diagnostic's message and span */
    private static function diagnostics(ParseResult $result): array
    {
        $lines = [];
        foreach ($result->diagnostics->all() as $diagnostic) {
            $lines[] = $diagnostic->message . ' @' . $diagnostic->span->start->offset . '-' . $diagnostic->span->end->offset;
        }

        return $lines;
    }

    /** @return array{int, int} */
    private static function extent(Node $node): array
    {
        return [$node->span()->start->offset, $node->span()->end->offset];
    }
}
