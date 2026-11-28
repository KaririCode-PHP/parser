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

        $this->assertContains(TokenKind::Variable, $kinds);
        $this->assertContains(TokenKind::Assign, $kinds);
        $this->assertContains(TokenKind::LiteralInteger, $kinds);
        $this->assertContains(TokenKind::Plus, $kinds);
    }

    public function testPrivateSetToken(): void
    {
        $cursor = $this->lexer->stream('<?php private(set)');
        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        $this->assertContains(TokenKind::KwPrivateSet, $kinds);
    }

    public function testProtectedSetToken(): void
    {
        $cursor = $this->lexer->stream('<?php protected(set)');
        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        $this->assertContains(TokenKind::KwProtectedSet, $kinds);
    }

    public function testInlineHtmlBeforeOpenTag(): void
    {
        $cursor = $this->lexer->stream('<html><?php echo 1;');
        $token = $cursor->consume();

        $this->assertSame(TokenKind::InlineHtml, $token->kind);
        $this->assertSame('<html>', $token->lexeme);
    }

    public function testStringLiteralTokenization(): void
    {
        $cursor = $this->lexer->stream('<?php "hello world"');
        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        $this->assertContains(TokenKind::LiteralString, $kinds);
    }

    public function testBlockCommentSkipped(): void
    {
        $cursor = $this->lexer->stream('<?php /* comment */ $x');
        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        $this->assertContains(TokenKind::Variable, $kinds);
        $this->assertNotContains(TokenKind::Comment, $kinds);
    }
}
