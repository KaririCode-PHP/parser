<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Tests\CanonicalTree;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The parser's loops end on common syntax and on recovery, on both cursors.
 *
 * The first source, common syntax followed by broken constructs, takes the
 * indexed cursor; the second ends in an unterminated comment, a lexical
 * error, which sends the parse to the streaming cursor (ADR-014). Both parse
 * under a one-second watchdog where pcntl is loaded: either parse takes about
 * a millisecond, so a parse still running after a second is stuck in a loop.
 *
 * The test exists for mutation testing as much as for its checks: Infection
 * runs the fastest covering test class first, and a parser mutant that loops
 * forever then fails here within a second instead of running into
 * Infection's five-second timeout. Keep it small and self-contained so that it
 * stays among the fastest classes. ParserProgressCertificationTest remains
 * the authority for each construct, with deterministic budgets.
 *
 * Each parse must also build the tree and the diagnostics recorded for it,
 * hashed from CanonicalTree: when Infection runs this class first, a mutant
 * that changes what these sources build fails here too, not only one that
 * loops. Which class runs first follows each shard's initial run, in random
 * order; the P0 acceptance ledger records what the checks changed in the
 * gate. A change that alters what these sources build fails here with the
 * new hash: check the change against the tests that describe it, then record
 * the hash.
 */
final class ParserTerminationSentinelTest extends TestCase
{
    private const string WATCHDOG = 'parse still running when the watchdog fired';

    /** @var list<array{string, bool, string}> body, whether its parse reports errors, hash of its tree and diagnostics */
    private const array CASES = [
        ['namespace N; use A\\{B, C}; declare(ticks=1); function f(int|string $a, A&B $b, ?C $c = null, D &$d): D|E {'
            . ' switch ($a) { case 1: break; default: return; } } abstract class K extends P { use T, U { T::a insteadof U;'
            . ' a as protected b; } public static int $s = 1; public int $h { get => 1; } final protected function m(): void {} }'
            . ' if ($a) { echo 1, 2; } else { return; } function g($a;) {} class A { ) } declare(1); class C { use A { ) }'
            . ' public int $a { ) } } use A\\{;', true, 'd81f534b9f4d9a9651c90c738411d56c'],
        ['$a; /*', true, '844f4db4d503e62181da120ec2405d09'],
    ];

    #[Test]
    public function loopsEndOnBothCursors(): void
    {
        $problems = [];
        $parser   = new PhpParser();
        foreach (self::CASES as [$body, $hasErrors, $recorded]) {
            $source = '<?php ' . $body;
            $result = self::parseWithin(1, $parser, $source);
            if ($result === null || $result->ast === null || $result->hasErrors() !== $hasErrors) {
                $problems[] = $source;
                break;
            }
            $built = \hash('xxh128', CanonicalTree::of([$result->ast, $result->diagnostics->all()]));
            if ($built !== $recorded) {
                $problems[] = "{$source} built {$built}";
                break;
            }
        }

        self::assertSame([], $problems);
    }

    /** The parse of $source, or null if it is still running after $seconds. */
    private static function parseWithin(int $seconds, PhpParser $parser, string $source): ?ParseResult
    {
        $parse = static fn(): ParseResult => $parser->parse($source, new ParseConfig(bind: false, typeCheck: false));
        if (!\function_exists('pcntl_alarm')) {
            return $parse();
        }

        $async = \pcntl_async_signals(true);
        \pcntl_signal(\SIGALRM, static function (): never {
            throw new \RuntimeException(self::WATCHDOG);
        });
        \pcntl_alarm($seconds);
        try {
            return $parse();
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== self::WATCHDOG) {
                throw $e;
            }

            return null;
        } finally {
            \pcntl_alarm(0);
            \pcntl_signal(\SIGALRM, \SIG_DFL);
            \pcntl_async_signals($async);
        }
    }
}
