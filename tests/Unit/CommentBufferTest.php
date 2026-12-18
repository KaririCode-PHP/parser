<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Lexer\CommentBuffer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The buffer keys comments by the index of the token after them and hands
 * each group out once.
 */
final class CommentBufferTest extends TestCase
{
    #[Test]
    public function recordedCommentsWaitForTheNextToken(): void
    {
        $buffer = new CommentBuffer();
        $buffer->record(start: 6, text: '/*a*/', line: 1, column: 6);
        $buffer->record(start: 12, text: '// b', line: 1, column: 12);

        self::assertSame([[6, '/*a*/', 1, 6], [12, '// b', 1, 12]], $buffer->pending);
        self::assertSame([], $buffer->byToken);
    }

    #[Test]
    public function thePendingCommentsBelongToTheTokenCountedNext(): void
    {
        $buffer = new CommentBuffer();
        $buffer->record(start: 6, text: '/*a*/', line: 1, column: 6);
        $buffer->attachPending(1);
        $buffer->record(start: 20, text: '# c', line: 2, column: 0);
        $buffer->attachPending(4);

        self::assertSame([1 => [[6, '/*a*/', 1, 6]], 4 => [[20, '# c', 2, 0]]], $buffer->byToken);
        self::assertSame([], $buffer->pending);
    }

    #[Test]
    public function takeHandsOutTheCommentsOfOneTokenOnce(): void
    {
        $buffer = new CommentBuffer();
        $buffer->load([3 => [[6, '/*a*/', 1, 6], [12, '// b', 1, 12]], 5 => [[30, '# c', 2, 0]]]);

        self::assertSame([[6, '/*a*/', 1, 6], [12, '// b', 1, 12]], $buffer->take(3));
        self::assertSame([], $buffer->take(3), 'handed out once');
        self::assertSame([5 => [[30, '# c', 2, 0]]], $buffer->byToken);
        self::assertSame([], $buffer->take(4), 'no comment before that token');
    }

    #[Test]
    public function mergeMovesTheCommentsOfALaterTokenBehindAnEarlierOnes(): void
    {
        $buffer = new CommentBuffer();
        $buffer->load([2 => [[6, '/*a*/', 1, 6]], 4 => [[16, '/*b*/', 1, 16], [22, '// c', 1, 22]], 7 => [[40, '# d', 2, 0]]]);

        $buffer->merge(4, 2);
        $buffer->merge(5, 2);
        $buffer->merge(7, 6);

        self::assertSame([2 => [[6, '/*a*/', 1, 6], [16, '/*b*/', 1, 16], [22, '// c', 1, 22]], 6 => [[40, '# d', 2, 0]]], $buffer->byToken);
    }

    #[Test]
    public function loadReplacesTheMap(): void
    {
        $buffer = new CommentBuffer();
        $buffer->record(start: 6, text: '/*a*/', line: 1, column: 6);
        $buffer->attachPending(1);
        $buffer->load([2 => [[9, '// x', 1, 9]]]);

        self::assertSame([2 => [[9, '// x', 1, 9]]], $buffer->byToken);
    }
}
