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
