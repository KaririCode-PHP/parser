<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\ValueObject\Comment;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A comment knows whether PHP reads it as a doc comment, and where it ends
 * from where it starts and its text.
 */
final class CommentTest extends TestCase
{
    /** @return array<string, array{string, bool}> the text; whether PHP's scanner yields T_DOC_COMMENT */
    public static function texts(): array
    {
        return [
            'space after the opener'    => ['/** a */', true],
            'tab after the opener'      => ["/**\tq*/", true],
            'newline after the opener'  => ["/**\n * a\n */", true],
            'carriage return after it'  => ["/**\r\n */", true],
            'no whitespace: /***/'      => ['/***/', false],
            'empty block comment /**/'  => ['/**/', false],
            'letter after the opener'   => ['/**x */', false],
            'block comment'             => ['/* a */', false],
            'unterminated opener alone' => ['/**', false],
            'line comment'              => ['// a', false],
            'hash comment'              => ['# a', false],
        ];
    }

    #[DataProvider('texts')]
    #[Test]
    public function aDocCommentIsTheOpenerFollowedByWhitespace(string $text, bool $doc): void
    {
        self::assertSame($doc, (new Comment(text: $text, line: 1, column: 0, offset: 6))->isDoc());
    }

    #[Test]
    public function aSingleLineCommentEndsOnItsLine(): void
    {
        $comment = new Comment(text: '/* ab */', line: 3, column: 4, offset: 20);

        self::assertEquals(new Span(new Position(line: 3, column: 4, offset: 20), new Position(line: 3, column: 12, offset: 28)), $comment->span());
    }

    #[Test]
    public function aMultiLineCommentEndsAfterItsLastLineBreak(): void
    {
        $comment = new Comment(text: "/**\n     * a\n     */", line: 2, column: 4, offset: 10);

        self::assertEquals(new Span(new Position(line: 2, column: 4, offset: 10), new Position(line: 4, column: 7, offset: 30)), $comment->span());
    }

    #[Test]
    public function carriageReturnsCountAsColumnsAsTheLexerCountsThem(): void
    {
        $comment = new Comment(text: "/*\r\n x */", line: 1, column: 6, offset: 6);

        self::assertEquals(new Span(new Position(line: 1, column: 6, offset: 6), new Position(line: 2, column: 5, offset: 15)), $comment->span());
    }
}
