<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LexerProgressCertificationTest extends TestCase
{
    #[Test]
    public function shortTransitionsMakeBoundedProgress(): void
    {
        foreach (['x', "<?php //x\n1;", '<?php /*x*/1;', '<?php $x++; $x->p;'] as $source) {
            self::assertBoundedStream($source);
        }
    }

    #[Test]
    public function mixedScannerPathsMakeBoundedProgress(): void
    {
        $source = <<<'SOURCE'
HTML <?= 1 ?>
more <?php #[A] $x = 0x123 + 0o73 + 0b101 + .5 + 1.23 + 1e+34; # hash
// line
/* block
more */ public(set) $x; yield from $x; yield /* comment */ from $x; yield // hi
from $x; yield # hi
from $x; yield nope; yield; $s = "a\"b
c"; $t = (int) 3; $u = <<<END
text
END;
$x ??= 1; $x <<= 1; $x **= 2; ?>
end
SOURCE;
        self::assertBoundedStream($source);
    }

    #[Test]
    public function everyByteInPhpModeMakesBoundedProgress(): void
    {
        for ($byte = 0; $byte <= 255; ++$byte) {
            self::assertBoundedStream('<?php ' . chr($byte) . ';');
        }
    }

    #[Test]
    public function exhaustedStreamsDoNotMaterializeLookahead(): void
    {
        $token = new Token(TokenKind::Variable, '$x', Span::zero());
        $stream = static function () use ($token): \Generator {
            yield $token;
        };

        foreach ([new TokenCursor($stream()), TokenCursor::fromTokens([$token])] as $cursor) {
            self::assertSame($token, $cursor->current());
            $eof = $cursor->peek(2);
            self::assertSame(TokenKind::Eof, $eof->kind);
            $buffered = $cursor->bufferedCount();
            self::assertLessThanOrEqual(2, $buffered);
            self::assertSame($eof, $cursor->peek(4096));
            self::assertSame($buffered, $cursor->bufferedCount());
            self::assertSame(0, $cursor->position());
            self::assertSame($token, $cursor->consume());
            self::assertTrue($cursor->isAtEnd());
        }
    }

    private static function assertBoundedStream(string $source): void
    {
        $bag = new DiagnosticBag();
        $checks = 0;
        $bytes = strlen($source);
        $budget = new ResourceBudget(new ResourceLimits(maxTokens: $bytes, cancellationProbe: static function () use (&$checks, $bytes): bool {
            return ++$checks > 4 * $bytes + 16;
        }), $bag);
        $end = 0;
        $eof = false;
        foreach ($budget->tokens((new PhpLexer())->tokens($source, $bag, $budget)) as $token) {
            self::assertFalse($eof, 'No token may follow EOF');
            $start = $token->span->start->offset;
            $next = $token->span->end->offset;
            self::assertGreaterThanOrEqual($end, $start);
            self::assertLessThanOrEqual($bytes, $next);
            self::assertSame(substr($source, $start, $next - $start), $token->lexeme);
            if ($token->kind === TokenKind::Eof) {
                self::assertSame($bytes, $start);
                self::assertSame($bytes, $next);
                $eof = true;
            } else {
                self::assertGreaterThan($start, $next);
            }
            $end = $next;
        }
        self::assertTrue($eof);
    }
}
