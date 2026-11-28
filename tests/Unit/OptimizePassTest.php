<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\TestCase;

// ADR-009: with ParseConfig::$optimize, a syntactically clean AST is
// memoised by source; Lex and Parse are skipped, Bind/TypeCheck still run.

final class OptimizePassTest extends TestCase
{
    public function testCleanAstIsReusedAndSemanticPassesStillRun(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $config = new ParseConfig(optimize: true);
        $source = '<?php class A { public int $x { get; } }';

        $first  = $parser->parse($source, $config);
        $second = $parser->parse($source, $config);

        $this->assertSame($first->ast, $second->ast);
        $this->assertArrayHasKey('Lex', $first->passTimings);
        $this->assertArrayNotHasKey('Lex', $second->passTimings);
        $this->assertArrayHasKey('Optimize', $second->passTimings);
        $this->assertSame([9314], array_map(static fn ($d): int => $d->code, $second->diagnostics->errors()));
    }

    public function testInvalidSourceIsNeverCached(): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false, optimize: true);

        $parser->parse('<?php $x = ;', $config);
        $again = $parser->parse('<?php $x = ;', $config);

        $this->assertArrayHasKey('Lex', $again->passTimings);
        $this->assertNotSame([], $again->diagnostics->errors());
    }

    public function testOptimizeOffRecordsNoOptimizeTiming(): void
    {
        $result = (new PhpParser())->parse('<?php 1;', new ParseConfig(bind: false, typeCheck: false));

        $this->assertArrayNotHasKey('Optimize', $result->passTimings);
    }
}
