<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ADR-009: with ParseConfig::$optimize, a syntactically clean AST is
// memoised by source; Lex and Parse are skipped, Bind/TypeCheck still run.

final class OptimizePassTest extends TestCase
{
    #[Test]
    public function cleanAstIsReusedAndSemanticPassesStillRun(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $config = new ParseConfig(optimize: true);
        $source = '<?php class A { public int $x { get; } }';

        $first  = $parser->parse($source, $config);
        $second = $parser->parse($source, $config);

        self::assertSame($first->ast, $second->ast);
        self::assertArrayHasKey('Lex', $first->passTimings);
        self::assertArrayNotHasKey('Lex', $second->passTimings);
        self::assertArrayHasKey('Optimize', $second->passTimings);
        self::assertSame([9814], array_map(static fn($d): int => $d->code, $second->diagnostics->errors()));
    }

    #[Test]
    public function invalidSourceIsNeverCached(): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false, optimize: true);

        $parser->parse('<?php $x = ;', $config);
        $again = $parser->parse('<?php $x = ;', $config);

        self::assertArrayHasKey('Lex', $again->passTimings);
        self::assertNotSame([], $again->diagnostics->errors());
    }

    #[Test]
    public function optimizeOffRecordsNoOptimizeTiming(): void
    {
        $result = (new PhpParser())->parse('<?php 1;', new ParseConfig(bind: false, typeCheck: false));

        self::assertArrayNotHasKey('Optimize', $result->passTimings);
    }
}
