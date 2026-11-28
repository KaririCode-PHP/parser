<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use PHPUnit\Framework\TestCase;

final class LexerTest extends TestCase
{
    private PhpLexer $lexer;

    protected function setUp(): void
    {
        $this->lexer = new PhpLexer();
    }

    public function testTokenizesSimpleExpression(): void
    {
        $cursor = $this->lexer->stream('<?php $x = 1 + 2;');
        $cursor->skipTrivia();

        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        self::assertContains(TokenKind::Variable, $kinds);
        self::assertContains(TokenKind::Assign, $kinds);
        self::assertContains(TokenKind::LiteralInteger, $kinds);
        self::assertContains(TokenKind::Plus, $kinds);
    }

    public function testPrivateSetToken(): void
    {
        $cursor = $this->lexer->stream('<?php private(set)');
        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        self::assertContains(TokenKind::KwPrivateSet, $kinds);
    }

    public function testProtectedSetToken(): void
    {
        $cursor = $this->lexer->stream('<?php protected(set)');
        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        self::assertContains(TokenKind::KwProtectedSet, $kinds);
    }

    public function testInlineHtmlBeforeOpenTag(): void
    {
        $cursor = $this->lexer->stream('<html><?php echo 1;');
        $token = $cursor->consume();

        self::assertSame(TokenKind::InlineHtml, $token->kind);
        self::assertSame('<html>', $token->lexeme);
    }

    public function testStringLiteralTokenization(): void
    {
        $cursor = $this->lexer->stream('<?php "hello world"');
        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        self::assertContains(TokenKind::LiteralString, $kinds);
    }

    public function testBlockCommentSkipped(): void
    {
        $cursor = $this->lexer->stream('<?php /* comment */ $x');
        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        self::assertContains(TokenKind::Variable, $kinds);
        self::assertNotContains(TokenKind::Comment, $kinds);
    }
}
