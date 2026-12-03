<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Lexer\CommentBuffer;
use PHPUnit\Framework\TestCase;

/**
 * The buffer keys comments by the index of the token after them and hands
 * each group out once.
 */
final class CommentBufferTest extends TestCase
{
    public function testRecordedCommentsWaitForTheNextToken(): void
    {
        $buffer = new CommentBuffer();
        $buffer->record(start: 6, text: '/*a*/', line: 1, column: 6);
        $buffer->record(start: 12, text: '// b', line: 1, column: 12);

        self::assertSame([[6, '/*a*/', 1, 6], [12, '// b', 1, 12]], $buffer->pending);
        self::assertSame([], $buffer->byToken);
    }

    public function testThePendingCommentsBelongToTheTokenCountedNext(): void
    {
        $buffer = new CommentBuffer();
        $buffer->record(start: 6, text: '/*a*/', line: 1, column: 6);
        $buffer->attachPending(1);
        $buffer->record(start: 20, text: '# c', line: 2, column: 0);
        $buffer->attachPending(4);

        self::assertSame([1 => [[6, '/*a*/', 1, 6]], 4 => [[20, '# c', 2, 0]]], $buffer->byToken);
        self::assertSame([], $buffer->pending);
    }

    public function testTakeHandsOutTheCommentsOfOneTokenOnce(): void
    {
        $buffer = new CommentBuffer();
        $buffer->load([3 => [[6, '/*a*/', 1, 6], [12, '// b', 1, 12]], 5 => [[30, '# c', 2, 0]]]);

        self::assertSame([[6, '/*a*/', 1, 6], [12, '// b', 1, 12]], $buffer->take(3));
        self::assertSame([], $buffer->take(3), 'handed out once');
        self::assertSame([5 => [[30, '# c', 2, 0]]], $buffer->byToken);
        self::assertSame([], $buffer->take(4), 'no comment before that token');
    }

    public function testMergeMovesTheCommentsOfALaterTokenBehindAnEarlierOnes(): void
    {
        $buffer = new CommentBuffer();
        $buffer->load([2 => [[6, '/*a*/', 1, 6]], 4 => [[16, '/*b*/', 1, 16], [22, '// c', 1, 22]], 7 => [[40, '# d', 2, 0]]]);

        $buffer->merge(4, 2);
        $buffer->merge(5, 2);
        $buffer->merge(7, 6);

        self::assertSame([2 => [[6, '/*a*/', 1, 6], [16, '/*b*/', 1, 16], [22, '// c', 1, 22]], 6 => [[40, '# d', 2, 0]]], $buffer->byToken);
    }

    public function testTakeRangeHandsOutTheCommentsOfSeveralTokensInOrderOnce(): void
    {
        $buffer = new CommentBuffer();
        $buffer->load([2 => [[6, '/*a*/', 1, 6]], 3 => [[12, '/*b*/', 1, 12], [18, '// c', 1, 18]], 5 => [[30, '# d', 2, 0]], 6 => [[40, '# e', 3, 0]]]);

        self::assertSame([[6, '/*a*/', 1, 6], [12, '/*b*/', 1, 12], [18, '// c', 1, 18], [30, '# d', 2, 0]], $buffer->takeRange(from: 2, to: 5));
        self::assertSame([], $buffer->takeRange(from: 1, to: 5), 'handed out once');
        self::assertSame([6 => [[40, '# e', 3, 0]]], $buffer->byToken);
        self::assertSame([[40, '# e', 3, 0]], $buffer->takeRange(from: 6, to: 6), 'a range of one token');
    }

    public function testLoadReplacesTheMap(): void
    {
        $buffer = new CommentBuffer();
        $buffer->record(start: 6, text: '/*a*/', line: 1, column: 6);
        $buffer->attachPending(1);
        $buffer->load([2 => [[9, '// x', 1, 9]]]);

        self::assertSame([2 => [[9, '// x', 1, 9]]], $buffer->byToken);
    }
}
