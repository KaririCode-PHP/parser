<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Expr\ArgumentPlaceholderNode;
use KaririCode\Parser\AST\Expr\FunctionCallNode;
use KaririCode\Parser\AST\Expr\PartialApplicationNode;
use KaririCode\Parser\AST\Expr\VariadicPlaceholderNode;
use KaririCode\Parser\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Php86PartialApplicationTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function validApplications(): array
    {
        return [
            'single' => ['f(1, ?)'],
            'two' => ['f(?, ?)'],
            'remaining' => ['f(1, ...)'],
            'mixed' => ['f(?, 2, ...)'],
            'named' => ['f(b: ?, a: 1)'],
            'named remaining' => ['f(b: 2, ...)'],
            'method' => ['$obj->f(1, ?)'],
            'static' => ['C::f(?, 2)'],
            'dynamic' => ['$fn(1, ?)'],
            'dynamic method' => ['$obj->{$method}(?)'],
        ];
    }

    #[DataProvider('validApplications')]
    public function testPartialApplicationHasDistinctAstAndVersionGate(string $expression): void
    {
        $source = '<?php ' . $expression . ';';
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $modern = new ParseConfig(optimize: true, targetVersion: PhpVersion::Php86);
        $printer = new PrettyPrinter(strict: true);
        $result = $parser->parse($source, $modern);
        self::assertFalse($result->hasErrors(), $source);
        self::assertNotNull($result->ast);
        $stmt = $result->ast->children()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $stmt);
        self::assertInstanceOf(PartialApplicationNode::class, $stmt->expression());
        self::assertSame($expression, $printer->print($stmt->expression()));

        foreach ([PhpVersion::Php84, PhpVersion::Php85] as $version) {
            $legacy = $parser->parse($source, new ParseConfig(optimize: true, targetVersion: $version));
            self::assertContains(DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE, array_map(static fn($d): int => $d->code, $legacy->diagnostics->errors()));
        }

        $again = $parser->parse($printer->printFile($result->ast), $modern);
        self::assertFalse($again->hasErrors());
        self::assertNotNull($again->ast);
        self::assertSame($printer->printFile($result->ast), $printer->printFile($again->ast));
    }

    public function testSinglePlaceholderAndRemainingPlaceholderAreDistinctFromFirstClassCallable(): void
    {
        $result = (new PhpParser())->parse('<?php f(?, ...); f(...);', new ParseConfig(targetVersion: PhpVersion::Php86));
        self::assertFalse($result->hasErrors());
        self::assertNotNull($result->ast);
        [$first, $second] = $result->ast->children();
        self::assertInstanceOf(ExpressionStmtNode::class, $first);
        self::assertInstanceOf(ExpressionStmtNode::class, $second);
        self::assertInstanceOf(PartialApplicationNode::class, $partial = $first->expression());
        self::assertInstanceOf(ArgumentPlaceholderNode::class, $partial->arguments()[0]);
        self::assertInstanceOf(VariadicPlaceholderNode::class, $partial->arguments()[1]);
        self::assertInstanceOf(FunctionCallNode::class, $second->expression());
    }

    public function testInvalidPartialApplicationsAreRejected(): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(targetVersion: PhpVersion::Php86);
        foreach (['new C(1, ?);', '$obj?->f(1, ?);', 'f(?, ...$args);', 'f(..., ?);', 'f(a: 1, ?);', 'f(a: ?, a: 1);'] as $body) {
            self::assertTrue($parser->parse('<?php ' . $body, $config)->hasErrors(), $body);
        }
    }

    public function testTrailingCommaAndGroupedReceiverContracts(): void
    {
        $parser = new PhpParser();
        $modern = new ParseConfig(targetVersion: PhpVersion::Php86);
        foreach (['f(1, ...,);', 'f(...,);', '($obj?->f)(?);'] as $body) {
            $source = '<?php ' . $body;
            self::assertFalse($parser->parse($source, $modern)->hasErrors(), $body);
            foreach ([PhpVersion::Php84, PhpVersion::Php85] as $version) {
                self::assertTrue($parser->parse($source, new ParseConfig(targetVersion: $version))->hasErrors(), $body);
            }
        }
        foreach (['($obj?->child)->f(?);', 'f(1, ..., ?);', 'f(a: ...);'] as $body) {
            self::assertTrue($parser->parse('<?php ' . $body, $modern)->hasErrors(), $body);
        }
    }

    public function testReadonlyDefaultsAreVersionGatedWithoutRejectingPromotedDefaults(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        foreach (['class C { public readonly int $x = 1; }', 'readonly class C { public int $x = 1; }'] as $body) {
            foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $version) {
                $result = $parser->parse('<?php ' . $body, new ParseConfig(targetVersion: $version));
                self::assertSame($version !== PhpVersion::Php86, $result->hasErrors(), $body);
            }
        }

        self::assertFalse($parser->parse('<?php class C { public function __construct(public readonly int $x = 1) {} }')->hasErrors());
    }
}
