<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Tests\CanonicalTree;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SemanticFeaturePassContractTest extends TestCase
{
    #[Test]
    public function featureGatingPreservesOrderedDiagnosticsAcrossVersions(): void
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
            '<?php namespace X; use \NoDiscard as ND; #[ND] function f(): int { return 1; } f();',
            '<?php namespace X { use \NoDiscard as ND; class C { #[ND] public static function f(): int { return 1; } } C::f(); }',
            '<?php #[\NoDiscard] function f(): void {} f();',
            '<?php function outer() { #[\NoDiscard] function f(): int { return 1; } f(); }',
            '<?php $f = #[\NoDiscard] function (): void {}; $g = #[\NoDiscard] fn(): int => 1;',
            '<?php class C { public int $x { #[\NoDiscard] get => 1; } }',
            '<?php namespace X; use \Other as NoDiscard; #[NoDiscard] function f(): int { return 1; } f();',
            '<?php class C { #[\NoDiscard] public function f(): int { return 1; } } $x = new C(); $x->f();',
            '<?php #[\NoDiscard] function f($a,$b): int { return 1; } f(1,2); $x = f(?);',
        ] as $source) {
            foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $version) {
                $reference = $parser->parse($source, new ParseConfig(limits: new ResourceLimits(), targetVersion: $version));
                $candidate = $parser->parse($source, new ParseConfig(targetVersion: $version));
                self::assertSame(CanonicalTree::of([$reference->ast, $reference->diagnostics->all(), $reference->diagnostics->isTruncated()]), CanonicalTree::of([$candidate->ast, $candidate->diagnostics->all(), $candidate->diagnostics->isTruncated()]), $source);
            }
        }
    }
}
