<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\FragmentContext;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\ResourceExhausted;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where PhpLexer itself had no test, the parser lexing with token_get_all():
 * strings nested in an interpolation, the `yield from` lookahead over an
 * unterminated comment or one that ends the source, positions after a block
 * comment, a fragment releasing its source when closed early or stopped by
 * the budget, and where the budget is polled: every 1,024 bytes from the
 * last poll, after a comment's `//`, at a heredoc body's first byte and,
 * after a heredoc opener inside an interpolation, at the right column. The
 * full gate left these PhpLexer.php mutants escaped
 * (docs/quality/mutation-escaped-record-wave-1.md).
 */
final class MutationLexerScanEdgesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function nestedStrings(): iterable
    {
        yield 'an escaped backslash in a nested single-quoted string' => ['"{$a[\'\\\\\']}"'];
        yield 'a double quote in a single-quoted string nested in a nested interpolation' => ['"{$a["{$b[\'"\']}"]}"'];
    }

    #[DataProvider('nestedStrings')]
    #[Test]
    public function aStringNestedInAnInterpolationEndsWhereZendEndsIt(string $string): void
    {
        $bag    = new DiagnosticBag();
        $tokens = iterator_to_array((new PhpLexer())->tokens("<?php {$string};", $bag), false);

        self::assertSame([TokenKind::OpenTag, TokenKind::LiteralString, TokenKind::Semicolon, TokenKind::Eof], self::kinds($tokens));
        self::assertSame($string, $tokens[1]->lexeme);
        self::assertTrue($bag->isEmpty());
    }

    /** @return iterable<string, array{string}> */
    public static function unterminatedCommentsAfterYield(): iterable
    {
        yield 'a slash right after the comment opener' => ['/*/ from x; }'];
        yield 'a comment opened right after another one closes' => ['/* a *//* b from x; }'];
    }

    #[DataProvider('unterminatedCommentsAfterYield')]
    #[Test]
    public function theYieldFromLookaheadReportsNoCommentItLeavesUnterminated(string $after): void
    {
        $bag    = new DiagnosticBag();
        $tokens = iterator_to_array((new PhpLexer())->tokens("<?php function g() { yield {$after}", $bag), false);

        self::assertSame(TokenKind::KwYield, $tokens[\count($tokens) - 2]->kind);
        self::assertSame(['Unterminated block comment'], array_map(static fn($d): string => $d->message, $bag->all()));
    }

    /** @return iterable<string, array{string}> */
    public static function commentsEndingTheSource(): iterable
    {
        yield 'line comment' => ['// c'];
        yield 'hash comment' => ['# c'];
    }

    #[DataProvider('commentsEndingTheSource')]
    #[Test]
    public function theYieldFromLookaheadReadsNothingPastTheSource(string $comment): void
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $tokens = iterator_to_array((new PhpLexer())->tokens("<?php function g() { yield {$comment}"), false);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
        self::assertSame([TokenKind::KwYield, TokenKind::Eof], self::kinds(\array_slice($tokens, -2)));
    }

    /** @return iterable<string, array{string}> */
    public static function multiLineSources(): iterable
    {
        yield 'a line break right before the end of a block comment' => ["<?php /*\n*/\$x;"];
        yield 'block comments over several lines' => ["<?php /* a\n b */ \$x; /* c\n\n d */ \$y;"];
        yield 'a doc comment' => ["<?php /**\n * doc\n */\nfunction f() {}"];
        yield 'a heredoc' => ["<?php \$x = <<<EOT\n  a \$b\n  EOT;\n\$y;"];
        yield 'a nowdoc' => ["<?php \$x = <<<'EOT'\na\nEOT;\n\$y;"];
        yield 'strings over several lines' => ["<?php \"a\nb\" . 'c\nd';\n\$z;"];
        yield 'inline HTML' => ["a\nb<?php\n\$x;\n?>\nc"];
    }

    #[DataProvider('multiLineSources')]
    #[Test]
    public function everyTokenStartsAndEndsWhereItsOffsetsSay(string $source): void
    {
        foreach ([null, self::budget()] as $budget) {
            foreach ((new PhpLexer())->tokens($source, new DiagnosticBag(), $budget) as $token) {
                foreach ([$token->span->start, $token->span->end] as $position) {
                    self::assertSame(self::lineAndColumn($source, $position->offset), [$position->line, $position->column], "{$token->kind->name} at {$position->offset}");
                }
            }
        }
    }

    #[Test]
    public function aFragmentClosedEarlyReleasesItsSource(): void
    {
        $lexer = new PhpLexer();

        foreach ($lexer->fragment(code: '$a + $b', offset: 0, bag: new DiagnosticBag()) as $token) {
            self::assertSame(TokenKind::Variable, $token->kind);

            break;
        }

        self::assertReleased($lexer);
    }

    #[Test]
    public function aFragmentStoppedByTheBudgetReleasesItsSource(): void
    {
        $lexer = new PhpLexer();
        $bag   = new DiagnosticBag();

        try {
            iterator_to_array($lexer->fragment(code: '$a + $b', offset: 0, bag: $bag, context: new FragmentContext(budget: new ResourceBudget(new ResourceLimits(cancellationProbe: static fn(): bool => true), $bag))), false);
            self::fail('a cancelled budget must stop the fragment');
        } catch (ResourceExhausted) {
        }

        self::assertReleased($lexer);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function polls(): iterable
    {
        yield 'every 1,024 bytes from the last poll' => ['<?php ' . str_repeat('x', 1023) . ';', ['5:1:5', '1029:1:1029']];
        yield 'not at the second byte of a comment that ends the source' => ['<?php ' . str_repeat('x', 1021) . ';//', ['5:1:5']];
        yield 'after the `//` of a comment' => ['<?php ' . str_repeat('x', 1021) . ";//\n", ['5:1:5', '1030:1:1030']];
        yield 'at the first byte of a heredoc body, on its line' => ['<?php $' . str_repeat('x', 1015) . " = <<<EOT\nab\nEOT;\n", ['5:1:5', '1032:2:0']];
        yield 'after a heredoc opener inside an interpolation, at its column' => ['<?php $' . str_repeat('x', 1012) . ";\"{\$a[<<<B\nb\nB]}\";", ['5:1:5', '1029:1:1029']];
    }

    /** @param list<string> $expected offset:line:column of each poll */
    #[DataProvider('polls')]
    #[Test]
    public function theBudgetIsPolledWhereTheScanIs(string $source, array $expected): void
    {
        self::assertSame($expected, self::pollPositions($source));
    }

    /**
     * Where each poll of the budget is, from the span of the resource-limit
     * diagnostic when the budget cancels at that poll.
     *
     * @return list<string>
     */
    private static function pollPositions(string $source): array
    {
        $positions = [];

        for ($cancelAt = 1; ; ++$cancelAt) {
            $calls  = 0;
            $bag    = new DiagnosticBag();
            $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$calls, $cancelAt): bool {
                return ++$calls === $cancelAt;
            }), $bag);

            try {
                iterator_to_array((new PhpLexer())->tokens($source, $bag, $budget), false);

                return $positions;
            } catch (ResourceExhausted) {
                $start       = $bag->all()[0]->span->start;
                $positions[] = "{$start->offset}:{$start->line}:{$start->column}";
            }
        }
    }

    private static function budget(): ResourceBudget
    {
        return new ResourceBudget(new ResourceLimits(), new DiagnosticBag());
    }

    /** @return array{int, int} the line and the byte column of $offset in $source */
    private static function lineAndColumn(string $source, int $offset): array
    {
        $before = substr($source, 0, $offset);
        $lastNl = strrpos($before, "\n");

        return [1 + substr_count($before, "\n"), $lastNl === false ? $offset : $offset - $lastNl - 1];
    }

    private static function assertReleased(PhpLexer $lexer): void
    {
        self::assertSame('', (new \ReflectionProperty(PhpLexer::class, 'source'))->getValue($lexer));
        self::assertNull((new \ReflectionProperty(PhpLexer::class, 'bag'))->getValue($lexer));
        self::assertNull((new \ReflectionProperty(PhpLexer::class, 'budget'))->getValue($lexer));
    }

    /**
     * @param list<Token> $tokens
     * @return list<TokenKind>
     */
    private static function kinds(array $tokens): array
    {
        return array_map(static fn(Token $token): TokenKind => $token->kind, $tokens);
    }
}
