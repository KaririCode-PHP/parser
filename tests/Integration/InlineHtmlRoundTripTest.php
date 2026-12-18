<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PhpParser\NodeDumper as OracleDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Inline HTML around close tags ────────────────────────────────────
//
// PHP's close tag takes the one newline right after it, so the output of
// a template depends on where that newline sits. The reprint must give
// nikic/php-parser the same InlineHTML values as the source.

final class InlineHtmlRoundTripTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function templates(): array
    {
        return [
            'close tag at the end'         => ["<?php echo 1; ?>\n"],
            'newline taken by the tag'     => ["<?php echo 1; ?>\nx"],
            'CRLF taken by the tag'        => ["<?php echo 1; ?>\r\nx\n"],
            'a second newline stays'       => ["a<?php ?>\n\nb"],
            'text right after the tag'     => ['<?php echo 1; ?>x'],
            'echo tag inside markup'       => ["<p><?= \$a ?>\n</p>\n"],
            'markup before the first tag'  => ["\n<html><?php echo 1;"],
            'shebang before strict types'  => ["#!/usr/bin/env php\n<?php\ndeclare(strict_types=1);\necho 1;\n"],
        ];
    }

    #[Test]
    public function textBeforeTheFirstTagStaysFirst(): void
    {
        $ast = (new PhpParser())->parse("#!/usr/bin/env php\n<?php\ndeclare(strict_types=1);\necho 1;\n", new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertInstanceOf(Node::class, $ast);

        // The CLI skips a shebang only on the first line, and strict_types must be the first statement.
        self::assertStringStartsWith("#!/usr/bin/env php\n<?php\ndeclare(strict_types = 1);\n", (new PrettyPrinter())->printFile($ast));
    }

    #[DataProvider('templates')]
    #[Test]
    public function theReprintOutputsWhatTheSourceOutputs(string $source): void
    {
        $ast = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertInstanceOf(Node::class, $ast);

        $reprint = (new PrettyPrinter())->printFile($ast);
        $oracle  = (new ParserFactory())->createForNewestSupportedVersion();
        $dumper  = new OracleDumper(['dumpComments' => false, 'dumpPositions' => false]);

        self::assertSame($dumper->dump($oracle->parse($source) ?? []), $dumper->dump($oracle->parse($reprint) ?? []), $reprint);
    }
}
