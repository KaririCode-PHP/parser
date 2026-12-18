<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Integration\KaririCodeDataFlowBridge;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class KaririCodeDataFlowBridgeTest extends TestCase
{
    #[Test]
    public function theStreamCarriesEveryTokenButEof(): void
    {
        $kinds = array_map(
            static fn(Token $token): TokenKind => $token->kind,
            iterator_to_array((new KaririCodeDataFlowBridge())->streamTokens('<?php echo $x;'), false),
        );

        self::assertSame([TokenKind::OpenTag, TokenKind::KwEcho, TokenKind::Variable, TokenKind::Semicolon], $kinds);
    }

    #[Test]
    public function tokensAreLexedAsTheyAreRead(): void
    {
        $stream = (new KaririCodeDataFlowBridge())->streamTokens("<?php\n" . str_repeat("\$a = 1;\n", 1000));

        self::assertSame(TokenKind::OpenTag, $stream->current()->kind);

        $stream->next();
        self::assertSame('$a', $stream->current()->lexeme);
        self::assertSame(2, $stream->current()->span->start->line);
    }

    #[Test]
    public function theLexerGeneratorEndsWithEof(): void
    {
        $kinds = array_map(
            static fn(Token $token): TokenKind => $token->kind,
            iterator_to_array((new PhpLexer())->tokens('<?php 1;'), false),
        );

        self::assertSame([TokenKind::OpenTag, TokenKind::LiteralInteger, TokenKind::Semicolon, TokenKind::Eof], $kinds);
    }
}
