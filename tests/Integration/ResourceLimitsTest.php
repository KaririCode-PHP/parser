<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResourceLimitsTest extends TestCase
{
    /** @return array<string, array{string, ResourceLimits, string}> */
    public static function rejectedSources(): array
    {
        return [
            'bytes' => ['<?php echo 1;', new ResourceLimits(maxSourceBytes: 5), 'source bytes'],
            'tokens' => ['<?php echo 1;', new ResourceLimits(maxTokens: 2), 'lexer tokens'],
            'nodes' => ['<?php echo 1;', new ResourceLimits(maxNodes: 2), 'AST nodes'],
            'depth' => ['<?php echo 1 + 2;', new ResourceLimits(maxTreeDepth: 2), 'AST depth'],
            'simple interpolation tokens' => ['<?php echo "$x $y $z";', new ResourceLimits(maxTokens: 4), 'lexer tokens'],
            'braced interpolation tokens' => ['<?php echo "{$a[1 + 2 + 3]}";', new ResourceLimits(maxTokens: 5), 'lexer tokens'],
            'wide statements' => ['<?php ' . str_repeat('echo 1;', 100), new ResourceLimits(maxNodes: 10), 'AST nodes'],
            'left-deep tree' => ['<?php echo 1' . str_repeat(' + 1', 100) . ';', new ResourceLimits(maxTreeDepth: 16), 'AST depth'],
        ];
    }

    #[DataProvider('rejectedSources')]
    public function testResourceExhaustionReturnsNoTree(string $source, ResourceLimits $limits, string $resource): void
    {
        $parser = new PhpParser();
        $result = $parser->parse($source, new ParseConfig(limits: $limits));

        self::assertNull($result->ast);
        self::assertTrue($result->hasErrors());
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $result->diagnostics->errors()[0]->code);
        self::assertSame('Resource limit exceeded: ' . $resource, $result->diagnostics->errors()[0]->message);
        self::assertFalse($parser->parse('<?php echo 1;')->hasErrors());
    }

    public function testResourceFailureStopsBeforeEndOfLongExpression(): void
    {
        $source = '<?php echo 1' . str_repeat(' + 1', 10000) . ';';
        $result = (new PhpParser())->parse($source, new ParseConfig(limits: new ResourceLimits(maxTreeDepth: 16)));
        self::assertNull($result->ast);
        self::assertLessThan(1000, $result->diagnostics->errors()[0]->span->end->offset);
    }

    public function testExactLimitsAndCachedInputCannotBypassBudgets(): void
    {
        $source = '<?php echo 1;';
        $parser = new PhpParser();
        $cached = $parser->parse($source, new ParseConfig(optimize: true));
        self::assertNotNull($cached->ast);

        $result = $parser->parse($source, new ParseConfig(limits: new ResourceLimits(maxSourceBytes: \strlen($source), maxTokens: 4, maxNodes: 3, maxTreeDepth: 3)));
        self::assertFalse($result->hasErrors());
        self::assertNotNull($result->ast);

        $rejected = $parser->parse($source, new ParseConfig(optimize: true, limits: new ResourceLimits(maxTokens: 1)));
        self::assertNull($rejected->ast);
        self::assertTrue($rejected->hasErrors());
    }
}
