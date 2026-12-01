<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\TestCase;

final class SemanticFeaturePassContractTest extends TestCase
{
    public function testFeatureGatingPreservesOrderedDiagnosticsAcrossVersions(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        foreach ([
            '<?php function plain(int $x): int { return $x; } plain(1);',
            '<?php namespace N; use \Override as O; class C { #[O] const X = 1; }',
            '<?php trait T { #[\Override] const X = 1; } class C { use T; }',
            '<?php if (true) { class C { #[\Override] const X = 1; } }',
            '<?php $c = new class { #[\Override] const X = 1; };',
            '<?php enum E { #[\Override] case X; }',
            '<?php function f($a, $b) {} function g() { return f(?); }',
            '<?php class C { #[\Override] const X = 1; } function f($a,$b) {} $x = f(?);',
            '<?php #[\NoDiscard] function f(): int { return 1; } f();',
            '<?php class C { #[Other] const X = 1; }',
        ] as $source) {
            foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $version) {
                $reference = $parser->parse($source, new ParseConfig(limits: new ResourceLimits(), targetVersion: $version));
                $candidate = $parser->parse($source, new ParseConfig(targetVersion: $version));
                self::assertSame(serialize([$reference->ast, $reference->diagnostics->all(), $reference->diagnostics->isTruncated()]), serialize([$candidate->ast, $candidate->diagnostics->all(), $candidate->diagnostics->isTruncated()]), $source);
            }
        }
    }
}
