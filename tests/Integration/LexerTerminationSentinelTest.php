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
 * input. Deliberately one short source and one assertion: when many classes
 * cover a mutated line, Infection runs the fastest one first, so this check
 * reaches a mutant that stops the lexer before tests without a budget can
 * loop on it until a memory limit or a timeout. The class carries its own
 * helper, which LexerTerminationPathsTest reuses for the other scanners, so
 * that nothing else has to load before it runs
 * (docs/quality/mutation-undecided-lexer-record.md).
 */
final class LexerTerminationSentinelTest extends TestCase
{
    private const string SOURCE = "<?php \$x = .5 + 0x1; // c\n/* b */ f('a' . \"b\"); ?>z";

    public function testTheCommonPathsEndWithinTheirBudget(): void
    {
        self::assertSame([], self::problems('common', self::SOURCE));
    }

    /**
     * Lexes a source under a budget and, only if it succeeds, without one.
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
