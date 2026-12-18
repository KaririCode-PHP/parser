<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Edges of the parser's support classes that no test reached: the cascade
 * window a cleared bag reports, a duration limit that has not run out, the
 * node a tree-depth limit of one rejects, and more than one write that only
 * PHP 8.6 accepts. The full gate left their mutants skipped behind tests
 * that run past Infection's five-second timeout
 * (docs/quality/mutation-undecided-record-4676ef0.md).
 */
final class MutationParserSupportEdgesTest extends TestCase
{
    #[Test]
    public function aClearedCascadeWindowHasNoTokensLeft(): void
    {
        $bag = new DiagnosticBag();
        $bag->suppressCascade(10, DiagnosticCode::UNEXPECTED_DELIMITER);
        self::assertSame(10, $bag->cascadeRemaining);

        $bag->clearCascade();
        self::assertSame(0, $bag->cascadeRemaining);
    }

    #[Test]
    public function aDurationLimitThatHasNotRunOutLetsTheParseFinish(): void
    {
        $result = self::budgeted('<?php f(1); class A { function b() { return [1, [2, [3]]]; } }', new ResourceLimits(maxDurationMs: 600_000));

        self::assertNotNull($result->ast);
        self::assertSame([], $result->diagnostics->all());
    }

    #[Test]
    public function aTreeDepthLimitOfOneRejectsTheFirstChild(): void
    {
        // The first node built below the root, not the root, crosses the limit.
        foreach (['<?php $a->b;' => [6, 8], '<?php f(1);' => [6, 7]] as $source => $span) {
            $result = self::budgeted($source, new ResourceLimits(maxTreeDepth: 1));
            $diagnostics = $result->diagnostics->all();

            self::assertNull($result->ast, $source);
            self::assertCount(1, $diagnostics, $source);
            self::assertSame('Resource limit exceeded: AST depth', $diagnostics[0]->message, $source);
            self::assertSame($span, [$diagnostics[0]->span->start->offset, $diagnostics[0]->span->end->offset], $source);
        }
    }

    #[Test]
    public function everyWriteOnlyPhp86AcceptsIsReported(): void
    {
        $result = (new PhpParser())->parse('<?php X->p = 1; Y->q = 2;', new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php85));
        $lines = [];
        foreach ($result->diagnostics->all() as $diagnostic) {
            $lines[] = $diagnostic->message . ' @' . $diagnostic->span->start->offset . '-' . $diagnostic->span->end->offset;
        }

        self::assertSame([
            'Writing a property of an object held in a constant requires PHP 8.6 @6-10',
            'Writing a property of an object held in a constant requires PHP 8.6 @16-20',
        ], $lines);
    }

    private static function budgeted(string $source, ResourceLimits $limits): ParseResult
    {
        return (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false, limits: $limits));
    }
}
