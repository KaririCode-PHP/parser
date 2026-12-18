<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\CommentBuffer;
use KaririCode\Parser\Core\Lexer\NativeTokenStream;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JitClosureContractsTest extends TestCase
{
    #[Test]
    public function joinExpectTicksCascadeSuppressionOnMatchedDelimiter(): void
    {
        $source   = '<?php $a = ($b);';
        $comments = new CommentBuffer();
        $bag      = new DiagnosticBag();
        $columns  = (new NativeTokenStream())->columns($source, $comments);
        self::assertNotNull($columns);

        $cursor = TokenCursor::fromColumns($columns, $bag);

        // Advance to `(`.
        while (!$cursor->check(TokenKind::LeftParen) && !$cursor->isAtEnd()) {
            $cursor->advance();
        }

        $open = $cursor->consumeHandle();
        $cursor->advance(); // consume `$b`

        // Simulate an active error cascade window of 1 token right before `)`.
        $bag->error(
            code: DiagnosticCode::UNEXPECTED_TOKEN,
            pass: PassKind::Parse,
            message: 'synthetic cascade opener',
            span: $cursor->currentSpan(),
        );
        $bag->suppressCascade(1, DiagnosticCode::UNEXPECTED_TOKEN);

        $span = $cursor->joinExpect($open, TokenKind::RightParen);

        self::assertSame(0, $bag->cascadeRemaining);
        self::assertSame(11, $span->startOffset);
        self::assertSame(15, $span->endOffset);
    }

    #[Test]
    public function joinExpectAndJoinPreviousMatchStreamedCursor(): void
    {
        $sources = [
            '<?php $x = foo(a: 1, ...$b, c: ($d + 2));',
            '<?php $x = foo(1, ?);',
            '<?php $x = [1, 2, 3]; $y = list($a, $b) = $x;',
            '<?php $x = isset($a, $b) ? empty($c) : eval($d);',
            '<?php $x = match ($v) { 1 => $a->b(), default => $a->{$k}() };',
            '<?php $x = exit(); $y = exit(...); $z = exit(1);',
            '<?php #[Attr(1)] readonly class C { public function m((A&B)|null $p): int { if ($p) { return 1; } elseif ($p === null) { return 2; } else { return 3; } } }',
            '<?php $x = ($a + 1',
            '<?php $x = foo(1, 2',
        ];

        $parser   = new PhpParser();
        $streamed = new ParseConfig(limits: new ResourceLimits(maxTokens: 100000));

        foreach ($sources as $source) {
            $columnarResult = $parser->parse($source);
            $streamedResult = $parser->parse($source, $streamed);

            self::assertSame(
                \serialize($streamedResult->ast),
                \serialize($columnarResult->ast),
                "AST mismatch for: {$source}",
            );
            self::assertCount(
                \count($streamedResult->diagnostics->all()),
                $columnarResult->diagnostics->all(),
                "Diagnostic count mismatch for: {$source}",
            );
        }
    }

    #[Test]
    public function joinPreviousPreservesSentinelCoordinatesAndEndpointIdentity(): void
    {
        $columns = (new NativeTokenStream())->columns('<?php $a;');
        self::assertNotNull($columns);

        $cursor   = TokenCursor::fromColumns($columns);
        $sentinel = $cursor->spanOf(-1);
        $first    = $cursor->consumeHandle();
        $expected = $cursor->join($sentinel, $first);
        $actual   = $cursor->joinPrevious($sentinel);

        self::assertTrue($actual->equals($expected));
        self::assertSame($sentinel->start, $actual->start);
        self::assertSame(0, $actual->start->line);
        self::assertSame(0, $actual->start->column);
        self::assertSame($expected->endOffset, $actual->endOffset);
    }

    #[Test]
    public function joinPreviousReturnsCoveringSpanAndExtendsNonCoveringSpan(): void
    {
        $columns = (new NativeTokenStream())->columns('<?php $a;');
        self::assertNotNull($columns);

        $cursor = TokenCursor::fromColumns($columns);
        $first  = $cursor->spanOf($cursor->consumeHandle());
        $second = $cursor->spanOf($cursor->consumeHandle());
        $cover  = $cursor->join($first, $second);

        self::assertSame($cover, $cursor->joinPrevious($cover));
        self::assertSame($second, $cursor->joinPrevious($second));

        $extended = $cursor->joinPrevious($first);
        self::assertNotSame($first, $extended);
        self::assertSame($first->startOffset, $extended->startOffset);
        self::assertSame($second->endOffset, $extended->endOffset);
        self::assertTrue($extended->equals($cover));
    }

    #[Test]
    public function spanMergeCoveringAndEqualityContracts(): void
    {
        $blank = Span::blankPacked();
        $outer = $blank->overPacked(0, 19, Span::pack(1, 1, 1, 20) ?? 0);
        $inner = $blank->overPacked(4, 9, Span::pack(1, 5, 1, 10) ?? 0);

        self::assertSame($outer, Span::merge($outer, $inner));
        self::assertSame($outer, Span::merge($inner, $outer));

        $left   = $blank->overPacked(0, 4, Span::pack(1, 1, 1, 5) ?? 0);
        $right  = $blank->overPacked(12, 17, Span::pack(2, 3, 2, 8) ?? 0);
        $merged = Span::merge($left, $right);

        self::assertSame(1, $merged->start->line);
        self::assertSame(1, $merged->start->column);
        self::assertSame(0, $merged->startOffset);
        self::assertSame(2, $merged->end->line);
        self::assertSame(8, $merged->end->column);
        self::assertSame(17, $merged->endOffset);

        $expected = new Span(new Position(1, 1, 0), new Position(2, 8, 17));
        self::assertTrue($merged->equals($expected));
        self::assertSame(\serialize($expected), \serialize(\unserialize(\serialize($merged))));
    }

    #[Test]
    public function nodeExtentFastPathAndParenthesizedSpan(): void
    {
        $blank     = Span::blankPacked();
        $span      = $blank->overPacked(1, 3, Span::pack(1, 2, 1, 4) ?? 0);
        $outerSpan = $blank->overPacked(0, 4, Span::pack(1, 1, 1, 5) ?? 0);
        $var       = new VariableNode('$a', $span);
        $parenthes = $var->withAttribute('parenthesizedSpan', $outerSpan);
        $otherAttr = $var->withAttribute('other', true);

        self::assertSame($span, $var->extent());
        self::assertSame($outerSpan, $parenthes->extent());
        self::assertSame($span, $otherAttr->extent());
    }

    #[Test]
    public function nativeTokenStreamCommentsAndCastsMatchCustomLexer(): void
    {
        $source = "<?php // first-line comment\n\$a = (int) \$b;\n\$c = ( \$d + 1 );\n#[Attr]\n# hash comment\n\$e = \\Foo\\Bar::baz();\n";

        $nativeComments = new CommentBuffer();
        $columns        = (new NativeTokenStream())->columns($source, $nativeComments);
        self::assertNotNull($columns);

        $customComments = new CommentBuffer();
        $customBag      = new DiagnosticBag();
        $customTokens   = [];

        foreach ((new PhpLexer())->tokens($source, $customBag, null, $customComments) as $tok) {
            $customTokens[] = $tok;

            if ($customComments->pending !== []) {
                $customComments->attachPending(\count($customTokens) - 1);
            }
        }

        self::assertCount(\count($customTokens), $columns[0]);
        self::assertSame($customComments->byToken, $nativeComments->byToken);

        foreach ($customTokens as $i => $tok) {
            self::assertSame($tok->kind, $columns[0][$i]);
            self::assertSame($tok->lexeme, $columns[1][$i]);
            self::assertSame($tok->span->startOffset, $columns[2][$i]);
        }
    }

    #[Test]
    public function shortAndLongTypeNamesDeprecationFastPath(): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(targetVersion: PhpVersion::Php86);

        $result = $parser->parse('<?php function f(int $a, FooBar $b, _ $c): void {}', $config);
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $fn = $result->ast->statements()[0];
        self::assertInstanceOf(FunctionNode::class, $fn);
        self::assertCount(3, $fn->params());

        $interp = $parser->parse('<?php $s = "prefix {$a->b(1, 2)} suffix";', $config);
        self::assertInstanceOf(BlockNode::class, $interp->ast);
        $stmt = $interp->ast->statements()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $stmt);
        self::assertSame([], $result->diagnostics->errors());
    }

    #[Test]
    public function namedArgumentAtEndOfInputAndCallSpan(): void
    {
        $parser = new PhpParser();
        $clean  = $parser->parse('<?php f(a: 1);');
        self::assertInstanceOf(BlockNode::class, $clean->ast);
        $stmt = $clean->ast->statements()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $stmt);
        self::assertInstanceOf(FunctionCallNode::class, $stmt->expression());
        self::assertSame(6, $stmt->expression()->span()->startOffset);
        self::assertSame(13, $stmt->expression()->span()->endOffset);

        $truncated = $parser->parse('<?php f(a');
        self::assertNotEmpty($truncated->diagnostics->errors());
    }

    #[Test]
    public function cleanInterpolatedAssignmentPreservesSharedSpanEndpoints(): void
    {
        $source = '<?php $x = "prefix {$a->b}";';
        self::assertNotNull((new NativeTokenStream())->columns($source));

        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertSame([], $result->diagnostics->all());
        self::assertInstanceOf(BlockNode::class, $result->ast);

        $stmt = $result->ast->statements()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $stmt);

        $assign = $stmt->expression();
        self::assertInstanceOf(AssignNode::class, $assign);
        self::assertInstanceOf(InterpolatedStringNode::class, $assign->value());

        self::assertSame($assign->target()->span()->start, $assign->span()->start);
        self::assertSame($assign->value()->span()->end, $assign->span()->end);

        $restored = \unserialize(\serialize($assign));
        self::assertInstanceOf(AssignNode::class, $restored);
        self::assertSame($restored->target()->span()->start, $restored->span()->start);
        self::assertSame($restored->value()->span()->end, $restored->span()->end);
    }
}
