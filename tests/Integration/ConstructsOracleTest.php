<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\NodeDumper;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PhpParser\NodeDumper as OracleDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Every construct, against nikic/php-parser ────────────────────────
//
// tests/Fixture/constructs.php holds one of every statement and
// expression of PHP 8.4 that `php -l` accepts. Its tokens, its tree and
// its reprint are recorded (constructs.tokens, .dump, .printed); the
// reprint must mean what the source meant, judged by the AST
// nikic/php-parser builds from each.

final class ConstructsOracleTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/../Fixture/constructs.php';

    private const string DUMP = __DIR__ . '/../Fixture/constructs.dump';

    private const string PRINTED = __DIR__ . '/../Fixture/constructs.printed';

    private const string TOKENS = __DIR__ . '/../Fixture/constructs.tokens';

    /** Every construct parses, binds and checks with only the deprecations Zend 8.5 raises on the fixture (ADR-016). */
    #[Test]
    public function everyConstructParsesBindsAndChecksWithoutADiagnostic(): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse(self::source());
        $found  = \array_map(static fn($d): array => [$d->code, $d->severity->name, $d->span->start->line, $d->message], $result->diagnostics->all());

        self::assertSame([
            [DiagnosticCode::DEPRECATED_SYNTAX, 'Warning', 98, 'Optional parameter $width declared before required parameter $depth is implicitly treated as a required parameter'],
            [DiagnosticCode::DEPRECATED_SYNTAX, 'Warning', 223, 'Non-canonical cast (integer) is deprecated, use the (int) cast instead'],
            [DiagnosticCode::DEPRECATED_SYNTAX, 'Warning', 223, 'Non-canonical cast (double) is deprecated, use the (float) cast instead'],
            [DiagnosticCode::DEPRECATED_SYNTAX, 'Warning', 223, 'Non-canonical cast (boolean) is deprecated, use the (bool) cast instead'],
            [DiagnosticCode::DEPRECATED_SYNTAX, 'Warning', 236, 'The backtick (`) operator is deprecated, use shell_exec() instead'],
            [DiagnosticCode::DEPRECATED_SYNTAX, 'Warning', 237, 'Using ${var} in strings is deprecated, use {$var} instead'],
        ], $found);
        self::assertFalse($result->hasErrors());
    }

    #[Test]
    public function theTreeIsTheRecordedOne(): void
    {
        self::assertStringEqualsFile(self::DUMP, (new NodeDumper())->dump(self::tree()));
    }

    #[Test]
    public function thePrintIsTheRecordedOne(): void
    {
        self::assertStringEqualsFile(self::PRINTED, (new PrettyPrinter())->printFile(self::tree()));
    }

    /** Every token with its kind, lexeme and the line, column and offset of both ends. */
    #[Test]
    public function theTokensAreTheRecordedOnes(): void
    {
        $lines = [];

        foreach ((new PhpLexer())->tokens(self::source()) as $token) {
            $start   = $token->span->start;
            $end     = $token->span->end;
            $lines[] = \sprintf('%d:%d@%d-%d:%d@%d %s %s', $start->line, $start->column, $start->offset, $end->line, $end->column, $end->offset, $token->kind->name, json_encode($token->lexeme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }

        self::assertStringEqualsFile(self::TOKENS, implode("\n", $lines) . "\n");
    }

    #[Test]
    public function theReprintMeansWhatTheSourceMeant(): void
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
