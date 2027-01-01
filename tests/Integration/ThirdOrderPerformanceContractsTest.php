<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Core\Lexer\CommentBuffer;
use KaririCode\Parser\Core\Lexer\FragmentContext;
use KaririCode\Parser\Core\Lexer\NativeTokenStream;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\Pratt\BindingPower;
use KaririCode\Parser\Core\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Core\Parser\Pratt\InterpolationSource;
use KaririCode\Parser\Core\Parser\Pratt\LiteralRules;
use KaririCode\Parser\Core\Parser\Pratt\StringInterpolation;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\ResourceExhausted;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\Core\Semantic\DataFlowOptions;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\EscapeState;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\Inheritance\ClassShape;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Core\Semantic\PhpTypeTransfer;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use KaririCode\Parser\Core\Token\SourceLines;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ThirdOrderPerformanceContractsTest extends TestCase
{
    #[Test]
    public function fragmentSpanTranslationMatchesReferenceIndex(): void
    {
        $fragments = [
            '$a + 12}',
            "$" . "a\r\n/* comment\n */ + 12}",
            "$" . "obj->method(\"nested {\$x}\", 'a\\'b')}",
            "$" . "a + <<<DOC\nbody {\$x}\nDOC\n}",
            "$" . "a + <<<'DOC'\r\nbody\r\nDOC\r\n}",
            "$" . "a + b<<<DOC\nbody\nDOC\n}",
            "$" . "a + b\"escaped\\\ntext\"}",
            "yield /* c\n */ from \$items}",
            "yield /* c\r\n */ \$items}",
            "/* unterminated\n",
            "\"unterminated {\$x",
            "\x00\x01\xff \$a}",
            "?>\r\nhtml<?php \$a}",
            "__halt_compiler();\nremaining}",
            \str_repeat(' ', 17000) . '$wide}',
            \str_repeat("\n", 17000) . '$deep}',
            '$é + 1}',
        ];

        foreach (['prefix ', "prefix\r\n"] as $prefix) {
            foreach ($fragments as $fragment) {
                $source = $prefix . $fragment;
                $origin = new Position(123, 73, 500);
                $index  = new InterpolationSource($source, new Span($origin, new Position(123, 73, 500 + \strlen($source))));
                $offset = \strlen($prefix);

                foreach ([false, true] as $bounded) {
                    $bag = new DiagnosticBag();
                    $budget = $bounded ? new ResourceBudget(new ResourceLimits(), $bag) : null;
                    $context = new FragmentContext($budget, $index->span, $index->relativePosition($offset));

                    foreach ((new PhpLexer())->fragment($source, $offset, $bag, $context) as $token) {
                        $translated = $token->span->translateFrom($origin);
                        $expected = new Span($index->position($token->span->startOffset), $index->position($token->span->endOffset));

                        self::assertTrue($expected->equals($translated), $token->kind->name . ' at ' . $token->span->startOffset);
                        self::assertSame(\serialize($expected), \serialize($translated));
                    }
                }
            }
        }
    }

    #[Test]
    public function unbudgetedRecoveryActuallyReusesTheProvenTerminalQuote(): void
    {
        $index = new InterpolationSource('$a {$b "', Span::zero());
        $interpolation = new StringInterpolation(new ExpressionParser());
        $recover = new \ReflectionMethod(StringInterpolation::class, 'recoveryFragmentTokens');
        $tail = \strlen($index->lexeme) - 1;

        $first = $recover->invoke($interpolation, $index, 0, new DiagnosticBag(), null);
        self::assertIsArray($first);
        self::assertNull($first[2]);
        self::assertSame($tail, $index->unclosedTail(0));

        // A semantically equivalent full re-lex would still return the skipped
        // tokens. Protect the bounded-work contract, not just the diagnostics.
        $retry = $recover->invoke($interpolation, $index, 0, new DiagnosticBag(), null);
        self::assertIsArray($retry);
        self::assertSame([$tail], $retry[1]);
        self::assertNull($retry[2]);
    }

    #[Test]
    public function closedFragmentDoesNotConsumeTheOneProofAttempt(): void
    {
        $index = new InterpolationSource('$a } $b "', Span::zero());
        $interpolation = new StringInterpolation(new ExpressionParser());
        $recover = new \ReflectionMethod(StringInterpolation::class, 'recoveryFragmentTokens');

        $closed = $recover->invoke($interpolation, $index, 0, new DiagnosticBag(), null);
        self::assertIsArray($closed);
        self::assertNotNull($closed[2]);

        $failed = $recover->invoke($interpolation, $index, 5, new DiagnosticBag(), null);
        self::assertIsArray($failed);
        self::assertNull($failed[2]);
        self::assertSame(\strlen($index->lexeme) - 1, $index->unclosedTail(5));
    }

    #[Test]
    public function unclosedSuffixProofPreservesRealLexerDiagnostics(): void
    {
        $prefix = "prefix\r\n";
        $fixtures = [
            '$a {$b ${name ',
            '$a {$b ${name "',
            '$a {$b ${name ' . "'",
            '$a {$b ${name `',
            '$a {$b ' . "\r\n" . 'yield from ${name "',
            '$a __halt_compiler abc def ghi ',
            '$a {$b {',
        ];

        foreach ($fixtures as $fixture) {
            $source = $prefix . $fixture;
            $lines = new SourceLines($source);
            $index = new InterpolationSource($source, new Span($lines->position(0), $lines->position(\strlen($source))));
            $start = \strlen($prefix);
            $index->rememberUnclosedSuffix($start);
            $end = $index->unclosedTail($start);
            self::assertNotNull($end);
            self::assertNull($index->unclosedTail($start - 1));

            for ($from = $start; $from <= $end; ++$from) {
                self::assertSame($end, $index->unclosedTail($from));

                foreach ([0, 200] as $limit) {
                    foreach ([false, true] as $cascade) {
                        self::assertSame(
                            self::observeUnclosedFragment(index: $index, offset: $from, limit: $limit, cascade: $cascade),
                            self::observeUnclosedFragment(index: $index, offset: $end, limit: $limit, cascade: $cascade),
                            'fragment at byte ' . $from,
                        );
                    }
                }
            }
        }
    }

    /** @return array{string, bool, int} */
    private static function observeUnclosedFragment(InterpolationSource $index, int $offset, int $limit, bool $cascade): array
    {
        $bag = new DiagnosticBag(max: $limit, maxNonErrors: $limit);
        if ($cascade) {
            $bag->suppressCascade(3, DiagnosticCode::UNEXPECTED_TOKEN);
        }

        $context = new FragmentContext(null, $index->span, $index->relativePosition($offset));
        foreach ((new PhpLexer())->fragment($index->lexeme, $offset, $bag, $context) as $token) {
            self::assertNotSame(TokenKind::RightBrace, $token->kind);
        }

        return [\serialize($bag->all()), $bag->isTruncated(), $bag->cascadeRemaining];
    }

    #[Test]
    public function unclosedSuffixProofRejectsContextDependentOrDiagnosticBytes(): void
    {
        foreach ([
            '$a {$b }',
            '$a /* unterminated',
            '$a // comment',
            "\$a \x01",
            '$a b"',
            '$a __HALT_COMPILER a b c "',
            '$a ?>',
            '$a é',
            '$a \\',
        ] as $source) {
            $index = new InterpolationSource($source, Span::zero());
            $index->rememberUnclosedSuffix(0);
            self::assertNull($index->unclosedTail(0));
            self::assertNull($index->unclosedTail(\strlen($source)));
        }
    }

    #[Test]
    public function nativeTokenStreamInPlaceNameMergeMatchesPhpLexerWithDenseComments(): void
    {
        $source = "<?php\n"
            . \str_repeat("/*a*/Foo\\ /*b*/Bar\\\\Baz /*c*/namespace\\ /*d*/class\\ \n", 60)
            . "/*tail*/\$x = 1;\n";

        $nativeComments = new CommentBuffer();
        $columns        = (new NativeTokenStream())->columns($source, $nativeComments);
        self::assertNotNull($columns);

        $lexerComments = new CommentBuffer();
        $lexerTokens   = [];
        foreach ((new PhpLexer())->tokens(source: $source, comments: $lexerComments) as $tok) {
            if ($lexerComments->pending !== []) {
                $lexerComments->attachPending(\count($lexerTokens));
            }
            $lexerTokens[] = $tok;
        }

        $cursor = TokenCursor::fromColumns($columns);
        self::assertCount(\count($lexerTokens), $columns[0]);

        foreach ($lexerTokens as $i => $expected) {
            self::assertSame($expected->kind, $columns[0][$i], 'kind at ' . $i);
            self::assertSame($expected->lexeme, $columns[1][$i], 'lexeme at ' . $i);
            self::assertTrue($expected->span->equals($cursor->spanOf($i)), 'span at ' . $i);
        }

        self::assertSame($lexerComments->byToken, $nativeComments->byToken);
    }

    #[Test]
    public function malformedBracedInterpolationPreservesLexicalDiagnosticsBudgetsAndRecovery(): void
    {
        $parser = new PhpParser();

        // Repeated unmatched openers followed by a valid closed inner interpolation.
        $source = '<?php $s = "' . \str_repeat('{$a ', 25) . '{$ok}";';
        $result = $parser->parse($source, new ParseConfig(bind: false, typeCheck: false));

        self::assertNotNull($result->ast);
        $errors = $result->diagnostics->errors();
        $unterm = \array_values(\array_filter(
            $errors,
            static fn($d): bool => $d->message === 'Unterminated or empty interpolation',
        ));
        self::assertCount(25, $unterm);

        // Verify strictly ascending diagnostic offsets and recovery of the closed {$ok}.
        $prev = -1;
        foreach ($unterm as $diag) {
            self::assertGreaterThan($prev, $diag->span->startOffset);
            $prev = $diag->span->startOffset;
        }

        $foundOk = false;
        $walk    = static function (Node $node) use (&$walk, &$foundOk): void {
            if ($node instanceof VariableNode && $node->name() === '$ok') {
                $foundOk = true;
            }
            foreach ($node->children() as $child) {
                $walk($child);
            }
        };
        $walk($result->ast);
        self::assertTrue($foundOk, 'Inner closed {$ok} must still be recovered');

        // Unclosed interpolation with no `}` anywhere must STILL emit lexical diagnostics (control char / comment).
        $withCtrl = $parser->parse("<?php \$s = \"{\$a \x01 /* unclosed\";", new ParseConfig(bind: false, typeCheck: false));
        $codes    = \array_map(static fn($d): int => $d->code, $withCtrl->diagnostics->errors());
        self::assertContains(DiagnosticCode::INVALID_CHARACTER, $codes);
        self::assertContains(DiagnosticCode::UNTERMINATED_BLOCK_COMMENT, $codes);
        self::assertContains(DiagnosticCode::UNEXPECTED_TOKEN, $codes);

        // Fragment lexing inside unclosed interpolation must still charge tokens against ResourceLimits.
        $limited = $parser->parse(
            '<?php $s = "' . \str_repeat('{$a ', 10) . '";',
            new ParseConfig(bind: false, typeCheck: false, limits: new ResourceLimits(maxTokens: 25)),
        );
        $limitCodes = \array_map(static fn($d): int => $d->code, $limited->diagnostics->errors());
        self::assertContains(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $limitCodes);
    }

    #[Test]
    public function nestedInterpolationAndBulkScanningMatchBudgetedLexing(): void
    {
        $inner  = \str_repeat('plain text without escapes ', 40);
        $source = "<?php\r\n"
            . "    \t  \$a = \"outer {$inner} {\$x[\"inner {\$y} \\n tail\"]} /* not comment */\";\r"
            . "/* multi\r\n   line\r   comment */ // line comment\n"
            . "\$b = \"{\\\$escaped} {\$arr[/* nested\nblock */ 'single \\' str' . /* ok */ 1]}\";\n"
            . "\$c = <<<EOD\r\n    heredoc {$inner}\r\n    EOD;\r\n"
            . "\$d = \"a\0b\"; // comment with \0 nul ?>\n";

        $unbudgetedComments = new CommentBuffer();
        $unbudgetedBag      = new DiagnosticBag();
        $unbudgeted         = [];
        foreach ((new PhpLexer())->tokens(source: $source, bag: $unbudgetedBag, comments: $unbudgetedComments) as $tok) {
            if ($unbudgetedComments->pending !== []) {
                $unbudgetedComments->attachPending(\count($unbudgeted));
            }
            $unbudgeted[] = $tok;
        }

        $budgetedComments = new CommentBuffer();
        $budgetedBag      = new DiagnosticBag();
        $budget           = new ResourceBudget(new ResourceLimits(), $budgetedBag);
        $budgeted         = [];
        foreach ((new PhpLexer())->tokens(source: $source, bag: $budgetedBag, budget: $budget, comments: $budgetedComments) as $tok) {
            if ($budgetedComments->pending !== []) {
                $budgetedComments->attachPending(\count($budgeted));
            }
            $budgeted[] = $tok;
        }

        self::assertCount(\count($budgeted), $unbudgeted);

        foreach ($budgeted as $i => $expected) {
            self::assertSame($expected->kind, $unbudgeted[$i]->kind, 'kind at ' . $i);
            self::assertSame($expected->lexeme, $unbudgeted[$i]->lexeme, 'lexeme at ' . $i);
            self::assertTrue($expected->span->equals($unbudgeted[$i]->span), 'span at ' . $i);
        }

        self::assertSame($budgetedComments->byToken, $unbudgetedComments->byToken);
        self::assertCount($budgetedBag->count(), $unbudgetedBag->all());

        // No-backslash decode fast path matches escaped path.
        self::assertSame('hello world', StringInterpolation::decodeDoubleQuoted('hello world'));
        self::assertSame("hello\nworld", StringInterpolation::decodeDoubleQuoted('hello\\nworld'));
    }

    #[Test]
    public function packedSpanBoundariesMergingEqualityAndSerialization(): void
    {
        $maxLine = 0x1FFFFF;
        $maxFld  = 0x3FFF;

        // Invalid/overflow inputs always return null regardless of integer width.
        self::assertNull(Span::pack(startLine: -1, startCol: 0, endLine: 0, endCol: 0));
        self::assertNull(Span::pack(startLine: 1, startCol: -1, endLine: 1, endCol: 0));
        self::assertNull(Span::pack(startLine: 5, startCol: 0, endLine: 4, endCol: 0));
        self::assertNull(Span::pack(startLine: $maxLine + 1, startCol: 0, endLine: $maxLine + 1, endCol: 0));
        self::assertNull(Span::pack(startLine: 1, startCol: $maxFld + 1, endLine: 1, endCol: 0));
        self::assertNull(Span::pack(startLine: 1, startCol: 0, endLine: 1 + $maxFld + 1, endCol: 0));
        self::assertNull(Span::pack(startLine: 1, startCol: 0, endLine: 1, endCol: $maxFld + 1));

        if (\PHP_INT_SIZE < 8) {
            self::assertNull(Span::pack(startLine: 1, startCol: 0, endLine: 1, endCol: 0));

            return;
        }

        // Valid 64-bit boundaries pack to non-negative ints.
        $pMin = Span::pack(startLine: 0, startCol: 0, endLine: 0, endCol: 0);
        $pMax = Span::pack(startLine: $maxLine, startCol: $maxFld, endLine: $maxLine + $maxFld, endCol: $maxFld);
        self::assertSame(0, $pMin);
        self::assertSame(\PHP_INT_MAX, $pMax);

        $blank  = Span::blankPacked();
        $p1     = Span::pack(startLine: 10, startCol: 4, endLine: 10, endCol: 9);
        $p2     = Span::pack(startLine: 12, startCol: 2, endLine: 13, endCol: 7);
        self::assertNotNull($p1);
        self::assertNotNull($p2);

        $s1     = $blank->overPacked(start: 100, end: 105, packed: $p1);
        $s2     = $blank->overPacked(start: 150, end: 180, packed: $p2);
        $s1Copy = $blank->overPacked(start: 100, end: 105, packed: $p1);

        // Packed-to-packed equality works without materializing, and distinguishes same-offset different-coords.
        self::assertTrue($s1->equals($s1Copy));
        self::assertFalse($s1->equals($s2));
        $pDiffCoords = Span::pack(startLine: 11, startCol: 0, endLine: 11, endCol: 5);
        self::assertNotNull($pDiffCoords);
        self::assertFalse($s1->equals($blank->overPacked(start: 100, end: 105, packed: $pDiffCoords)));

        // Packed merge in normal and reversed order preserves exact coordinates and containment.
        $merged    = Span::merge($s1, $s2);
        $mergedRev = Span::merge($s2, $s1);
        self::assertTrue($merged->equals($mergedRev));
        self::assertSame($merged, Span::merge($merged, $s1));
        self::assertTrue($merged->equals(Span::merge($s1, $merged)));
        self::assertSame([100, 180], [$merged->startOffset, $merged->endOffset]);
        self::assertSame([10, 4, 100], [$merged->start->line, $merged->start->column, $merged->start->offset]);
        self::assertSame([13, 7, 180], [$merged->end->line, $merged->end->column, $merged->end->offset]);

        // Cross-representation merge (packed + SourceLines + materialized + Position) over UTF-8 and CRLF.
        $utfSrc = "<?php\r\n\$a = \"olá 🚀\";\r\n\$b = 1;\n";
        $lines  = new SourceLines($utfSrc);
        $srcBlk = Span::blank($lines);
        $lSpan  = $srcBlk->over(7, 25);
        $pStart = $lines->position(0);
        $pEnd   = $lines->position(5);
        $pk0    = Span::pack($pStart->line, $pStart->column, $pEnd->line, $pEnd->column);
        self::assertNotNull($pk0);
        $pkSpan = $blank->overPacked(0, 5, $pk0);
        $cross  = Span::merge($pkSpan, $lSpan);
        self::assertTrue($cross->equals(new Span($pStart, $lines->position(25))));

        // Out-of-range deltaLine merge falls back cleanly to position-backed Span.
        $pFar  = Span::pack(startLine: 20000, startCol: 1, endLine: 20000, endCol: 5);
        self::assertNotNull($pFar);
        $sFar  = $blank->overPacked(start: 500000, end: 500004, packed: $pFar);
        $sNear = $blank->overPacked(start: 100, end: 105, packed: $p1);
        $big   = Span::merge($sNear, $sFar);
        self::assertSame([10, 4, 20000, 5], [$big->start->line, $big->start->column, $big->end->line, $big->end->column]);

        // Serialization and != against position-built spans match ADR-020.
        $built = new Span(new Position(line: 10, column: 4, offset: 100), new Position(line: 10, column: 9, offset: 105));
        self::assertTrue($s1Copy->equals($built));
        self::assertNotEquals($built, $s1Copy);
        self::assertSame(\serialize($built), \serialize($s1Copy));
        $rt = \unserialize(\serialize($s1Copy));
        self::assertInstanceOf(Span::class, $rt);
        self::assertTrue($rt->equals($built));
    }

    #[Test]
    public function phpLexerReleasesSourceAfterCompletionEarlyCloseAndBudgetAbort(): void
    {
        $lexer      = new PhpLexer();
        $sourceProp = new \ReflectionProperty(PhpLexer::class, 'source');
        $bagProp    = new \ReflectionProperty(PhpLexer::class, 'bag');
        $commProp   = new \ReflectionProperty(PhpLexer::class, 'comments');

        $payload = '<?php ' . \str_repeat('$x = 1; ', 100);

        // 1. Normal completion of tokens().
        \iterator_to_array($lexer->tokens(source: $payload, bag: new DiagnosticBag(), comments: new CommentBuffer()), false);
        self::assertSame('', $sourceProp->getValue($lexer));
        self::assertNull($bagProp->getValue($lexer));
        self::assertNull($commProp->getValue($lexer));

        // 2. Early generator close via break.
        foreach ($lexer->tokens(source: $payload, bag: new DiagnosticBag(), comments: new CommentBuffer()) as $tok) {
            self::assertSame(TokenKind::OpenTag, $tok->kind);
            break;
        }
        self::assertSame('', $sourceProp->getValue($lexer));
        self::assertNull($bagProp->getValue($lexer));

        // 3. Budget abort inside tokens().
        $bag     = new DiagnosticBag();
        $budget  = new ResourceBudget(new ResourceLimits(cancellationProbe: static fn(): bool => true), $bag);
        $aborted = false;
        try {
            \iterator_to_array($lexer->tokens(source: $payload, bag: $bag, budget: $budget, comments: new CommentBuffer()), false);
        } catch (ResourceExhausted) {
            $aborted = true;
        }
        self::assertTrue($aborted);
        self::assertSame('', $sourceProp->getValue($lexer));
        self::assertNull($bagProp->getValue($lexer));

        // 4. Normal completion of fragment() + instance reuse.
        $fragTokens = \iterator_to_array($lexer->fragment(code: '$a + $b', offset: 0, bag: new DiagnosticBag()), false);
        self::assertSame('', $sourceProp->getValue($lexer));
        self::assertGreaterThanOrEqual(4, \count($fragTokens));

        $reused = \iterator_to_array($lexer->tokens('<?php echo 1;'), false);
        self::assertSame(TokenKind::KwEcho, $reused[1]->kind);

        // 5. Retained streaming AST remains valid after lexer teardown and subsequent parses.
        $parser    = new PhpParser();
        $streamSrc = "<?php\n" . \str_repeat("\$v = 1;\n", 9000);
        $retained  = $parser->parse($streamSrc, new ParseConfig(bind: false, typeCheck: false));
        self::assertNotNull($retained->ast);
        $expected = (new SourceLines($streamSrc))->position($retained->ast->span()->endOffset);
        unset($streamSrc);
        $parser->parse('<?php $other = 2;', new ParseConfig(bind: false, typeCheck: false));
        self::assertSame($expected->line, $retained->ast->span()->end->line);
    }

    #[Test]
    public function literalRulesInPlaceIndentationCoversAllEdgeCases(): void
    {
        self::assertNull(LiteralRules::indentation("<<<EOD\n    line1\n    \n    line2\r\n    EOD"));
        self::assertNull(LiteralRules::indentation("<<<EOD\n\tline1\n\tEOD"));
        self::assertNull(LiteralRules::indentation("<<<EOD\n    EOD"));
        self::assertSame(
            LiteralRules::MIXED_INDENTATION,
            LiteralRules::indentation("<<<EOD\n    ok\n \tEOD"),
        );
        self::assertSame(
            LiteralRules::MIXED_INDENTATION,
            LiteralRules::indentation("<<<EOD\n    ok\n\tbad\n    EOD"),
        );
        self::assertSame(
            'Invalid body indentation level (expecting an indentation level of at least 4)',
            LiteralRules::indentation("<<<EOD\n    ok\n  short\n    EOD"),
        );

        // Interpolation span covering a body line start exempts that line.
        $heredoc = "<<<EOD\n    {\$a +\n1}\n    EOD";
        $from    = \strpos($heredoc, '{$a');
        $close   = \strpos($heredoc, '}');
        self::assertIsInt($from);
        self::assertIsInt($close);
        self::assertNull(LiteralRules::indentation($heredoc, [[$from, $close + 1]]));
    }

    #[Test]
    public function semanticInheritanceAndDataFlowContracts(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());

        // Deep hierarchy with #[\Override] mismatch (method + promoted property), 3-level abstract propagation
        // through a failing concrete intermediate class, and Closure/static variance checks.
        $code = <<<'PHP'
<?php
abstract class Base {
    abstract public function mustImpl(): void;
    public int $p = 1;
    public function make(): callable { return static fn() => null; }
}
class Mid extends Base {
    public function mustImpl(): void {}
    public function make(): \Closure { return static fn() => null; }
}
class Leaf extends Mid {
    #[\Override]
    public function ghost(): void {}
}
class PromotedBad extends Mid {
    public function __construct(#[\Override] public int $missing = 1) {}
}
class MissingAbstract extends Base {}
class GrandChildMissingAbstract extends MissingAbstract {}
PHP;
        $result = $parser->parse($code, new ParseConfig(bind: true, typeCheck: true, targetVersion: PhpVersion::Php85));
        $msgs   = \array_map(static fn($d): string => $d->message, $result->diagnostics->errors());
        self::assertContains('Leaf::ghost() has #[\Override] attribute, but no matching parent method exists', $msgs);
        self::assertContains('PromotedBad::$missing has #[\Override] attribute, but no matching parent property exists', $msgs);
        self::assertContains('Class MissingAbstract contains 1 abstract method and must therefore be declared abstract or implement the remaining method (Base::mustImpl)', $msgs);
        self::assertContains('Class GrandChildMissingAbstract contains 1 abstract method and must therefore be declared abstract or implement the remaining method (Base::mustImpl)', $msgs);

        // ClassShape::isSubtypeOf() iterative class & interface checks.
        $iface                 = new ClassShape('I', ClassShape::INTERFACE, null, []);
        $root                  = new ClassShape('Root', 0, null, ['I']);
        $root->interfaces['i'] = $iface;
        $child                 = new ClassShape('Child', 0, 'Root', []);
        $child->parent         = $root;
        $other                 = new ClassShape('Other', 0, null, []);
        self::assertTrue($child->isSubtypeOf($root));
        self::assertTrue($child->isSubtypeOf($iface));
        self::assertFalse($child->isSubtypeOf($other));

        // EscapeState::mayEscape() direct root, transitive link, cycle, equivalent region instance, unreachable, saturated.
        $r0 = new HeapRegion(HeapRegionKind::Object_, 's0');
        $r1 = new HeapRegion(HeapRegionKind::Object_, 's1');
        $r2 = new HeapRegion(HeapRegionKind::Object_, 's2');
        $r3 = new HeapRegion(HeapRegionKind::Object_, 's3');

        $state = EscapeState::empty()
            ->expose(PointsToSet::region($r0))
            ->link(PointsToSet::region($r0), PointsToSet::region($r1))
            ->link(PointsToSet::region($r1), PointsToSet::region($r2))
            ->link(PointsToSet::region($r2), PointsToSet::region($r0));

        self::assertTrue($state->mayEscape($r0));
        self::assertTrue($state->mayEscape(new HeapRegion(HeapRegionKind::Object_, 's2')));
        self::assertFalse($state->mayEscape($r3));
        self::assertTrue($state->invalidate()->mayEscape($r3));

        // DataFlowWorklist FIFO convergence on sequential diamonds + reversed-edge fixed-point parity + no partial leak on low maxSteps.
        $diamonds = "<?php\nfunction f(\$c) {\n    \$x = 1;\n"
            . \str_repeat("    if (\$c) { \$x = 2; } else { \$x = 'a'; }\n", 14)
            . "    return \$x;\n}\n";
        $parsed = (new PhpParser())->parse($diamonds, new ParseConfig(bind: false, typeCheck: false));
        self::assertNotNull($parsed->ast);
        $fn = $parsed->ast->children()[0] ?? null;
        self::assertInstanceOf(FunctionNode::class, $fn);
        $body = $fn->body();
        self::assertInstanceOf(BlockNode::class, $body);
        $graph = ControlFlowBuilder::build($body);
        self::assertNotNull($graph);

        $revEdges = [];
        foreach ($graph->edges as $from => $edges) {
            $revEdges[$from] = \array_reverse($edges);
        }
        $revGraph = new ControlFlowGraph(entry: $graph->entry, exit: $graph->exit, vertices: $graph->vertices, edges: $revEdges);

        $tDomain = new PhpTypeTransfer();
        $solved  = DataFlowSolver::solve($graph, $tDomain, TypeEnvironment::empty());
        $revSol  = DataFlowSolver::solve($revGraph, $tDomain, TypeEnvironment::empty());
        self::assertNotNull($solved);
        self::assertNotNull($revSol);
        self::assertTrue($tDomain->equivalent($solved[$graph->exit], $revSol[$graph->exit]));

        $hDomain = new PhpHeapTransfer(scopeId: 'diamonds', trackLocalReferences: true);
        $hSolved = DataFlowSolver::solve($graph, $hDomain, HeapFlowState::empty());
        $hRev    = DataFlowSolver::solve($revGraph, $hDomain, HeapFlowState::empty());
        self::assertNotNull($hSolved);
        self::assertNotNull($hRev);
        self::assertTrue($hDomain->equivalent($hSolved[$graph->exit], $hRev[$graph->exit]));

        // Exhausted worklist budget must return null (no incomplete semantic facts escape).
        self::assertNull(DataFlowSolver::solve($graph, $tDomain, TypeEnvironment::empty(), new DataFlowOptions(maxSteps: 5)));
    }

    #[Test]
    public function foldedParserConstantsMatchCanonicalDefinitions(): void
    {
        self::assertSame(ErrorRecovery::MAX_DEPTH, (new \ReflectionClassConstant(ExpressionParser::class, 'MAX_DEPTH'))->getValue());
        self::assertSame(ErrorRecovery::MAX_CHAIN, (new \ReflectionClassConstant(ExpressionParser::class, 'MAX_CHAIN'))->getValue());
        self::assertSame(BindingPower::ASSIGNMENT, (new \ReflectionClassConstant(ExpressionParser::class, 'BP_ASSIGNMENT'))->getValue());
        self::assertSame(ErrorRecovery::MAX_DEPTH, (new \ReflectionClassConstant(PhpParser::class, 'MAX_DEPTH'))->getValue());
        self::assertSame(BindingPower::LOWEST, (new \ReflectionMethod(ExpressionParser::class, 'parse'))->getParameters()[1]->getDefaultValue());
    }

    /**
     * Each `{$` read the rest of the literal again, so 2,000 of them in 8 KB
     * took 19 seconds. The bytes read, and not the time, show that the work
     * grows with the literal: they are at most four times as many, and 64 KiB.
     */
    #[Test]
    #[Group('fail-closed')]
    public function theWorkOnUnclosedInterpolationsGrowsWithTheLiteral(): void
    {
        $interpolation = new StringInterpolation(new ExpressionParser());
        $braced        = new \ReflectionMethod(StringInterpolation::class, 'braced');
        $read          = new \ReflectionProperty(InterpolationSource::class, 'read');

        foreach (['{$a;', '{$a # '] as $unit) {
            foreach ([8_192, 16_384] as $openers) {
                $index = new InterpolationSource('"' . \str_repeat($unit, $openers) . '"', Span::zero());
                $bag   = new DiagnosticBag();

                for ($i = 0; $i < $openers; ++$i) {
                    $opener = 1 + $i * \strlen($unit);
                    self::assertSame([null, $opener], $braced->invoke($interpolation, $index, $opener, $opener + 1, $bag, false, null));
                }

                self::assertLessThanOrEqual(4 * \strlen($index->lexeme) + 65_536, $read->getValue($index));
                self::assertGreaterThan(1, $bag->errorCount(), 'the first ones are reported');
                self::assertFalse($bag->isTruncated(), 'and the rest is text');
            }
        }
    }

    /** Closed code is read once, whatever the length of the literal is. */
    #[Test]
    public function aLongValidLiteralKeepsAllItsInterpolations(): void
    {
        $count  = 30_000;
        $result = (new PhpParser())->parse('<?php "' . \str_repeat('{$a} ', $count) . '";', new ParseConfig(bind: false, typeCheck: false));

        self::assertFalse($result->hasErrors());
        $statement = $result->ast?->children()[0] ?? null;
        $string    = $statement?->children()[0] ?? null;
        self::assertInstanceOf(InterpolatedStringNode::class, $string);
        self::assertCount(2 * $count, $string->parts());
    }
}
