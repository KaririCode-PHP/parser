<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Tests\CanonicalTree;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class IndexedSyntaxCursorTest extends TestCase
{
    #[Test]
    public function indexedCursorRespectsMarksAndReleasesHistory(): void
    {
        $tokens = iterator_to_array((new PhpLexer())->tokens('<?php $x = 1; $y = 2;'), false);
        $cursor = TokenCursor::fromTokens(tokens: $tokens, retainHistory: false);
        $outer = $cursor->mark();
        self::assertSame($tokens[0], $cursor->consume());
        $inner = $cursor->mark();
        self::assertSame($tokens[1], $cursor->consume());
        $cursor->restore($inner);
        self::assertSame($tokens[1], $cursor->current());
        $cursor->restore($outer);
        self::assertSame($tokens[0], $cursor->current());
        while (!$cursor->isAtEnd()) {
            $cursor->consume();
        }
        self::assertLessThanOrEqual(2, $cursor->bufferedCount());
        self::assertSame(TokenKind::Eof, $cursor->peek(99)->kind);
        self::assertSame(TokenKind::Eof, $cursor->peek(-99)->kind);
    }

    #[Test]
    public function forwardIndexedCursorRejectsOutOfOrderMarks(): void
    {
        $cursor = TokenCursor::fromTokens(tokens: iterator_to_array((new PhpLexer())->tokens('<?php $x;'), false), retainHistory: false);
        $outer = $cursor->mark();
        $cursor->consume();
        $cursor->mark();
        $this->expectException(\LogicException::class);
        $cursor->restore($outer);
    }

    #[Test]
    public function tokenBudgetAbortRetainsReusableStreamingPipeline(): void
    {
        $parser = new PhpParser();
        for ($i = 0; $i < 16; ++$i) {
            $result = $parser->parse('<?php echo 1;', new ParseConfig(limits: new ResourceLimits(maxTokens: 2)));
            self::assertNull($result->ast);
            self::assertTrue($result->hasErrors());
            self::assertSame('Resource limit exceeded: lexer tokens', $result->diagnostics->errors()[0]->message);
            self::assertFalse($parser->parse('<?php echo 1;')->hasErrors());
        }
    }

    #[Test]
    public function parserMatchesStreamingDiagnosticsAndAst(): void
    {
        $parser = new PhpParser();
        $streaming = new ParseConfig(bind: false, typeCheck: false, limits: new ResourceLimits());
        $normal = new ParseConfig(bind: false, typeCheck: false);
        foreach ([
            '<?php function f($x) { return $x + 1; }',
            "<?php \$x = ; \x01 \$y = 'missing",
            '<?php function f( { return [1, ; }',
            '<?php /* missing',
            '<?php ' . str_repeat(';', 17000),
            '<?php /*' . str_repeat('x', 65536) . '*/ 1;',
        ] as $source) {
            $expected = $parser->parse($source, $streaming);
            $actual = $parser->parse($source, $normal);
            self::assertSame(CanonicalTree::of([$expected->ast, $expected->diagnostics->all()]), CanonicalTree::of([$actual->ast, $actual->diagnostics->all()]));
            self::assertGreaterThanOrEqual(0.0, $actual->passTimings['Lex']);
            self::assertGreaterThanOrEqual(0.0, $actual->passTimings['Parse']);
        }
    }
}
