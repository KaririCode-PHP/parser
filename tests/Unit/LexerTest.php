<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Token;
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

        self::assertSame([TokenKind::OpenTag, TokenKind::Variable], $kinds);
    }

    public function testNotEqualHasTwoSpellings(): void
    {
        self::assertSame(
            [TokenKind::OpenTag, TokenKind::LiteralInteger, TokenKind::NotEqual, TokenKind::LiteralInteger, TokenKind::NotEqual, TokenKind::LiteralInteger, TokenKind::Semicolon, TokenKind::Eof],
            $this->kinds('<?php 1 <> 2 != 3;'),
        );
        self::assertSame(TokenKind::Spaceship, $this->kinds('<?php 1 <=> 2;')[2]);
    }

    public function testTheEchoTagAndTheOpenTagInAnyCaseOpenPhp(): void
    {
        self::assertSame([TokenKind::InlineHtml, TokenKind::OpenTagWithEcho, TokenKind::Variable, TokenKind::CloseTag, TokenKind::Eof], $this->kinds('<p><?= $x ?>'));
        self::assertSame([TokenKind::OpenTag, TokenKind::KwEcho, TokenKind::LiteralInteger, TokenKind::Semicolon, TokenKind::Eof], $this->kinds('<?PHP echo 1;'));
        self::assertSame('<?PHP', iterator_to_array($this->lexer->tokens('<?PHP 1;'), false)[0]->lexeme);
        self::assertSame([TokenKind::OpenTagShort, TokenKind::KwEcho, TokenKind::LiteralInteger, TokenKind::Semicolon, TokenKind::Eof], $this->kinds('<? echo 1;'));
    }

    /** @return list<TokenKind> */
    private function kinds(string $source): array
    {
        return array_map(static fn(Token $token): TokenKind => $token->kind, iterator_to_array($this->lexer->tokens($source), false));
    }
}
