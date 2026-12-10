<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\TestCase;

/**
 * The paths every PHP file takes end within a budget proportional to the
 * input. Deliberately one short source: when many classes cover a mutated
 * line, Infection runs the fastest one first, so this check reaches a mutant
 * that stops the lexer before tests without a budget can loop on it until a
 * memory limit or a timeout. The class carries its own helper, which
 * LexerTerminationPathsTest reuses for the other scanners, so that nothing
 * else has to load before it runs
 * (docs/quality/mutation-undecided-lexer-record.md).
 *
 * The source must also lex to the tokens recorded for it. By the baseline
 * coverage and class times of run 48541164662, this class is the fastest one
 * covering 543 killed mutants of PhpLexer: 121 failed here, the others ran
 * on to another test, 113 seconds of PHPUnit time in all.
 */
final class LexerTerminationSentinelTest extends TestCase
{
    private const string SOURCE = "<?php \$x = .5 + 0x1; // c\n/* b */ f('a' . \"b\"); ?>z";

    private const string WATCHDOG = 'lexer still running when the watchdog fired';

    /** What SOURCE lexes to: each token's kind, line:column, offsets and lexeme. */
    private const array TOKENS = [
        'OpenTag 1:0 0-5 <?php',
        'Variable 1:6 6-8 $x',
        'Assign 1:9 9-10 =',
        'LiteralFloat 1:11 11-13 .5',
        'Plus 1:14 14-15 +',
        'LiteralInteger 1:16 16-19 0x1',
        'Semicolon 1:19 19-20 ;',
        'Identifier 2:8 34-35 f',
        'LeftParen 2:9 35-36 (',
        "LiteralString 2:10 36-39 'a'",
        'Concat 2:14 40-41 .',
        'LiteralString 2:16 42-45 "b"',
        'RightParen 2:19 45-46 )',
        'Semicolon 2:20 46-47 ;',
        'CloseTag 2:22 48-50 ?>',
        'InlineHtml 2:24 50-51 z',
        'Eof 2:25 51-51 ',
    ];

    public function testTheCommonPathsEndWithinTheirBudget(): void
    {
        self::assertSame([], self::problems('common', self::SOURCE));
        self::assertSame(self::TOKENS, self::tokens(self::SOURCE));
    }

    /**
     * Lexes a source under a budget and, only if it succeeds, without one,
     * within a one-second watchdog where pcntl is loaded.
     * Reports progress violations before entering an unbounded scan. The
     * budget's cancellation probe gives up after four
     * checks per byte, as LexerProgressCertificationTest's does. In both
     * modes every token must start at or after the previous
     * end, consume a byte and stay inside the source. The checks cost no
     * assertion per token.
     *
     * @return list<string>
     */
    public static function problems(string $label, string $source): array
    {
        if (!\function_exists('pcntl_alarm')) {
            return self::bounded($label, $source);
        }

        // A scan that stops reaching the budget's checks can still loop: a
        // one-second watchdog ends it. Lexing a short source takes well
        // under a millisecond.
        $async = \pcntl_async_signals(true);
        \pcntl_signal(\SIGALRM, static function (): never {
            throw new \RuntimeException(self::WATCHDOG);
        });
        \pcntl_alarm(1);
        try {
            return self::bounded($label, $source);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== self::WATCHDOG) {
                throw $e;
            }

            return ["{$label}: still lexing when the watchdog fired"];
        } finally {
            \pcntl_alarm(0);
            \pcntl_signal(\SIGALRM, \SIG_DFL);
            \pcntl_async_signals($async);
        }
    }

    /** @return list<string> */
    private static function tokens(string $source): array
    {
        $tokens = [];
        foreach ((new PhpLexer())->tokens($source, new DiagnosticBag()) as $token) {
            $start    = $token->span->start;
            $tokens[] = "{$token->kind->name} {$start->line}:{$start->column} {$start->offset}-{$token->span->end->offset} {$token->lexeme}";
        }

        return $tokens;
    }

    /** @return list<string> */
    private static function bounded(string $label, string $source): array
    {
        $bytes = \strlen($source);
        $checks = 0;
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(
            maxTokens: $bytes,
            isCancelled: static function () use (&$checks, $bytes): bool {
                return ++$checks > 4 * $bytes + 16;
            },
        ), $bag);

        $problems = self::progress("budgeted {$label}", $source, $budget->tokens((new PhpLexer())->tokens($source, $bag, $budget)));
        if ($problems !== []) {
            return $problems;
        }

        return self::progress("unbudgeted {$label}", $source, (new PhpLexer())->tokens($source, new DiagnosticBag()));
    }

    /**
     * @param iterable<Token> $tokens
     * @return list<string>
     */
    private static function progress(string $label, string $source, iterable $tokens): array
    {
        $bytes = \strlen($source);
        $end = 0;
        $count = 0;
        foreach ($tokens as $token) {
            $start = $token->span->start->offset;
            $next = $token->span->end->offset;
            if ($token->kind === TokenKind::Eof) {
                return $start === $bytes && $next === $bytes ? [] : ["{$label}: EOF at {$start}-{$next} of {$bytes}"];
            }
            if ($start < $end || $next <= $start || $next > $bytes || ++$count > $bytes) {
                return ["{$label}: token {$count} spans {$start}-{$next} after {$end}"];
            }
            $end = $next;
        }

        return ["{$label}: no EOF"];
    }
}
