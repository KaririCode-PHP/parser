<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\TestCase;

/**
 * Fast, bounded checks of common syntax and recovery paths.
 *
 * The broader ParserProgressCertificationTest remains the authority for
 * individual constructs. This sentinel reaches shared parser loops early
 * during mutation testing without changing Infection's timeout or ordering.
 */
final class ParserTerminationSentinelTest extends TestCase
{
    /** @var list<array{string, bool}> */
    private const array CASES = [
        ['function f(int $a, string $b) {} class A { public static int $a; private function f() {} } if ($a) { echo 1, 2; } else { return; }', false],
        ['class A { ) }', true],
        ['function f(int $a int $b) {}', true],
    ];

    public function testCommonSyntaxAndRecoveryMakeBoundedProgress(): void
    {
        $problems = [];
        foreach (self::CASES as [$body, $hasErrors]) {
            $source = '<?php ' . $body;
            $bytes = \strlen($source);
            $checks = 0;
            $limits = new ResourceLimits(
                maxTokens: $bytes,
                maxNodes: 4 * $bytes,
                maxTreeDepth: 64,
                maxRecursionDepth: 64,
                isCancelled: static function () use (&$checks, $bytes): bool {
                    return ++$checks > 16 * $bytes + 64;
                },
            );
            $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false, limits: $limits));
            if ($result->ast === null || $result->hasErrors() !== $hasErrors) {
                $problems[] = $source;
                break;
            }
        }

        self::assertSame([], $problems);
    }
}
