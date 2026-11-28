<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Visitor\NodeDumper;
use KaririCode\Parser\Visitor\PrettyPrinter;
use PhpParser\NodeDumper as OracleDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

// ── Every construct, against nikic/php-parser ────────────────────────
//
// tests/Fixtures/constructs.php holds one of every statement and
// expression of PHP 8.4 that `php -l` accepts. Its tree is recorded in
// constructs.dump; its reprint must mean what the source meant, judged by
// the AST nikic/php-parser builds from each.

final class ConstructsOracleTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/../Fixtures/constructs.php';

    private const string DUMP = __DIR__ . '/../Fixtures/constructs.dump';

    public function testEveryConstructParsesBindsAndChecksWithoutADiagnostic(): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse(self::source());

        self::assertSame([], $result->diagnostics->all());
        self::assertFalse($result->hasErrors());
    }

    public function testTheTreeIsTheRecordedOne(): void
    {
        self::assertStringEqualsFile(self::DUMP, (new NodeDumper())->dump(self::tree()));
    }

    public function testTheReprintMeansWhatTheSourceMeant(): void
    {
        $reprint = (new PrettyPrinter())->printFile(self::tree());
        $oracle  = (new ParserFactory())->createForNewestSupportedVersion();
        $dumper  = new OracleDumper(['dumpComments' => false, 'dumpPositions' => false]);

        self::assertSame(
            $dumper->dump($oracle->parse(self::source()) ?? []),
            $dumper->dump($oracle->parse($reprint) ?? []),
            $reprint,
        );
    }

    private static function source(): string
    {
        $source = file_get_contents(self::FIXTURE);
        self::assertIsString($source);

        return $source;
    }

    private static function tree(): Node
    {
        $ast = (new PhpParser())->parse(self::source(), new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertInstanceOf(Node::class, $ast);

        return $ast;
    }
}
