<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Token\TokenCursor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CursorBufferedPeekContractTest extends TestCase
{
    #[Test]
    public function bufferedPeeksDoNotAdvanceGenerator(): void
    {
        $tokens = iterator_to_array((new PhpLexer())->tokens('<?php $x = 1; $y = 2;'), false);
        $pulled = 0;
        $generator = (static function () use ($tokens, &$pulled): \Generator {
            foreach ($tokens as $token) {
                ++$pulled;
                yield $token;
            }
        })();
        $cursor = new TokenCursor(generator: $generator, retainHistory: false);
        $lookahead = $cursor->peek(3);
        $count = $pulled;
        self::assertSame($tokens[3], $lookahead);
        for ($i = 0; $i < 32; ++$i) {
            self::assertSame($tokens[0], $cursor->peek());
            self::assertSame($lookahead, $cursor->peek(3));
        }
        self::assertSame($count, $pulled);
        $mark = $cursor->mark();
        self::assertSame($tokens[0], $cursor->consume());
        self::assertSame($tokens[1], $cursor->consume());
        $cursor->restore($mark);
        self::assertSame($tokens[0], $cursor->current());
        self::assertSame($count, $pulled);
    }

    #[Test]
    public function exhaustionAndReleasedHistoryKeepSentinelBehavior(): void
    {
        $cursor = new TokenCursor(generator: (new PhpLexer())->tokens('<?php $x;'), retainHistory: false);
        while (!$cursor->isAtEnd()) {
            $cursor->consume();
        }
        self::assertSame(TokenKind::Eof, $cursor->peek(99)->kind);
        self::assertSame(TokenKind::Eof, $cursor->peek(-99)->kind);
        self::assertSame(TokenKind::Eof, $cursor->current()->kind);
        self::assertLessThanOrEqual(3, $cursor->bufferedCount());
    }
}
