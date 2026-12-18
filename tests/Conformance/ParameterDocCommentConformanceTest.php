<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Conformance;

use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── PHP 8.6 parameter doc comments (ADR-015) ─────────────────────────
//
// A parameter's doc comment is the one ReflectionParameter::getDocComment()
// gives under Zend 8.6, pinned in the shared fixtures, except where they
// document a divergence. tools/quality/php86-parameter-doc-oracle.php
// checks the pins against Zend 8.6 itself.

final class ParameterDocCommentConformanceTest extends TestCase
{
    /** @return array<string, array{string, list<string|false>}> source; the doc comment of each parameter, false for none */
    public static function cases(): array
    {
        /** @var array<string, array{0: string, 1: string|list<string>, 2: list<string|false>, 3?: list<string|false>}> $cases */
        $cases = require __DIR__ . '/../Fixture/php86-parameter-doc-cases.php';
        $out   = [];

        foreach ($cases as $id => $case) {
            $out[$id] = ["<?php\n" . $case[0] . "\n", $case[3] ?? $case[2]];
        }

        return $out;
    }

    /** @param list<string|false> $expected */
    #[DataProvider('cases')]
    #[Test]
    public function eachParameterHoldsTheDocCommentPhp86BindsToIt(string $source, array $expected): void
    {
        foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $target) {
            self::assertSame($expected, self::docComments($source, new ParseConfig(targetVersion: $target, bind: false, typeCheck: false)), $target->name);
        }

        self::assertSame($expected, self::docComments($source, new ParseConfig(limits: new ResourceLimits(), bind: false, typeCheck: false)), 'streamed route');
    }

    /** @return list<string|false> */
    private static function docComments(string $source, ParseConfig $config): array
    {
        $ast = (new PhpParser())->parse($source, $config)->ast;
        self::assertNotNull($ast);

        $docs = [];
        $walk = static function (Node $node) use (&$walk, &$docs): void {
            if ($node instanceof ParamNode) {
                $docs[] = $node->docComment()->text ?? false;
            }

            foreach ($node->children() as $child) {
                $walk($child);
            }
        };
        $walk($ast);

        return $docs;
    }
}
