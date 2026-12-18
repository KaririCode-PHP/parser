<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LexerTest extends TestCase
{
    private PhpLexer $lexer;

    protected function setUp(): void
    {
        $this->lexer = new PhpLexer();
    }

    #[Test]
    public function tokenizesSimpleExpression(): void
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

    #[Test]
    public function privateSetToken(): void
    {
        $cursor = $this->lexer->stream('<?php private(set)');
        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        self::assertContains(TokenKind::KwPrivateSet, $kinds);
    }

    #[Test]
    public function protectedSetToken(): void
    {
        $cursor = $this->lexer->stream('<?php protected(set)');
        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        self::assertContains(TokenKind::KwProtectedSet, $kinds);
    }

    #[Test]
    public function inlineHtmlBeforeOpenTag(): void
    {
        $cursor = $this->lexer->stream('<html><?php echo 1;');
        $token = $cursor->consume();

        self::assertSame(TokenKind::InlineHtml, $token->kind);
        self::assertSame('<html>', $token->lexeme);
    }

    #[Test]
    public function stringLiteralTokenization(): void
    {
        $cursor = $this->lexer->stream('<?php "hello world"');
        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        self::assertContains(TokenKind::LiteralString, $kinds);
    }

    #[Test]
    public function blockCommentSkipped(): void
    {
        $cursor = $this->lexer->stream('<?php /* comment */ $x');
        $kinds = [];
        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind;
        }

        self::assertSame([TokenKind::OpenTag, TokenKind::Variable], $kinds);
    }

    #[Test]
    public function pipeForwardIsDistinctFromBitwiseOr(): void
    {
        $source = '<?php $a|>$b | $c |= $d;';
        $tokens = iterator_to_array($this->lexer->tokens($source), false);
        self::assertSame(TokenKind::PipeForward, $tokens[2]->kind);
        self::assertSame('|>', $tokens[2]->lexeme);
        self::assertSame(8, $tokens[2]->span->start->offset);
        self::assertSame(10, $tokens[2]->span->end->offset);
        self::assertSame(TokenKind::Pipe, $tokens[4]->kind);
        self::assertSame(TokenKind::OrAssign, $tokens[6]->kind);
        self::assertSame(TokenKind::Pipe, $this->kinds('<?php $a | > $b;')[2]);
    }

    #[Test]
    public function notEqualHasTwoSpellings(): void
    {
        self::assertSame(
            [TokenKind::OpenTag, TokenKind::LiteralInteger, TokenKind::NotEqual, TokenKind::LiteralInteger, TokenKind::NotEqual, TokenKind::LiteralInteger, TokenKind::Semicolon, TokenKind::Eof],
            $this->kinds('<?php 1 <> 2 != 3;'),
        );
        self::assertSame(TokenKind::Spaceship, $this->kinds('<?php 1 <=> 2;')[2]);
    }

    #[Test]
    public function theEchoTagAndTheOpenTagInAnyCaseOpenPhp(): void
    {
        self::assertSame([TokenKind::InlineHtml, TokenKind::OpenTagWithEcho, TokenKind::Variable, TokenKind::CloseTag, TokenKind::Eof], $this->kinds('<p><?= $x ?>'));
        self::assertSame([TokenKind::OpenTag, TokenKind::KwEcho, TokenKind::LiteralInteger, TokenKind::Semicolon, TokenKind::Eof], $this->kinds('<?PHP echo 1;'));
        self::assertSame('<?PHP', iterator_to_array($this->lexer->tokens('<?PHP 1;'), false)[0]->lexeme);
        self::assertSame([TokenKind::OpenTagShort, TokenKind::KwEcho, TokenKind::LiteralInteger, TokenKind::Semicolon, TokenKind::Eof], $this->kinds('<? echo 1;'));
    }

    #[Test]
    public function aFloatMayStartWithItsDecimalPoint(): void
    {
        self::assertSame([TokenKind::OpenTag, TokenKind::Variable, TokenKind::Identical, TokenKind::LiteralFloat, TokenKind::Semicolon, TokenKind::Eof], $this->kinds('<?php $x === .0;'));
        self::assertSame(['.5e3', '.5_0', '1.'], array_map(
            static fn(Token $token): string => $token->lexeme,
            array_values(array_filter(iterator_to_array($this->lexer->tokens('<?php .5e3 + .5_0 + 1.;'), false), static fn(Token $token): bool => $token->kind === TokenKind::LiteralFloat)),
        ));
        self::assertSame([TokenKind::OpenTag, TokenKind::LiteralFloat, TokenKind::Concat, TokenKind::LiteralFloat, TokenKind::Semicolon, TokenKind::Eof], $this->kinds('<?php 1.5 . .5;'));
        self::assertSame(TokenKind::Ellipsis, $this->kinds('<?php f(...$a);')[3]);
    }

    /** The Zend scanner ends a line comment at "\r" too: what follows on the old Mac line is code. */
    #[Test]
    public function aLineCommentEndsAtACarriageReturn(): void
    {
        self::assertSame([TokenKind::OpenTag, TokenKind::Identifier, TokenKind::LeftParen, TokenKind::RightParen, TokenKind::Semicolon, TokenKind::Eof], $this->kinds("<?php // a\rf();"));
        self::assertSame([TokenKind::OpenTag, TokenKind::Identifier, TokenKind::Semicolon, TokenKind::Eof], $this->kinds("<?php # a\r\nf;"));
    }

    #[Test]
    public function theCloseTagTakesTheNewlineRightAfterIt(): void
    {
        $lexemes = static fn(string $source): array => array_map(
            static fn(Token $token): string => $token->lexeme,
            iterator_to_array((new PhpLexer())->tokens($source), false),
        );

        self::assertSame(['<?php', '?>' . "\n", 'x', ''], $lexemes("<?php ?>\nx"));
        self::assertSame(['<?php', '?>' . "\r\n", "\nx", ''], $lexemes("<?php ?>\r\n\nx"));
        self::assertSame(['<?php', '?>' . "\r", 'x', ''], $lexemes("<?php ?>\rx"));
        self::assertSame(['<?php', '?>', ' x', ''], $lexemes('<?php ?> x'));
        self::assertSame(2, iterator_to_array((new PhpLexer())->tokens("<?php ?>\nx"), false)[2]->span->start->line);
    }

    /** @return list<TokenKind> */
    private function kinds(string $source): array
    {
        return array_map(static fn(Token $token): TokenKind => $token->kind, iterator_to_array($this->lexer->tokens($source), false));
    }
}
