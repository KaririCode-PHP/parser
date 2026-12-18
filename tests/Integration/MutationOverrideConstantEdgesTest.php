<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Semantic\OverrideConstantRules;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\SemanticContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Edges of OverrideConstantRules that escaped mutants of the full gate
 * showed untested: where declarations and imports are read, which parents
 * are known, when the search ends, and where the budget is polled.
 *
 * Each source runs through the pass alone, with a budget (no lookup cache)
 * and without one (the cache), and both must give the same messages. The
 * cases Zend can judge are also in the PHP 8.6 fixtures.
 */
final class MutationOverrideConstantEdgesTest extends TestCase
{
    private const string NO_MATCH = 'C::X has #[\Override] attribute, but no matching parent constant exists';

    /** @return array<string, array{string, list<string>}> */
    public static function sources(): array
    {
        return [
            'a class in a braced namespace' => ['namespace N { class C { #[\Override] const X = 1; } }', ['N\C::X has #[\Override] attribute, but no matching parent constant exists']],
            'names after an empty braced namespace are global' => ['namespace N {} class C { #[Override] const X = 1; }', [self::NO_MATCH]],
            'a later use does not reach an earlier class' => ['class C { #[O] const X = 1; } use Override as O;', []],
            'a later use does not reach an earlier nested class' => ['if (true) { class C { #[O] const X = 1; } } use Override as O;', []],
            'a conditional parent is not known' => ['if (true) { class P {} } class C extends P { #[\Override] const X = 1; }', []],
            'an anonymous class does not end the index' => ['$x = new class {}; class P {} class C extends P { #[\Override] const X = 1; }', [self::NO_MATCH]],
            'a member without the attribute does not end the check' => ['class C { const Y = 1; #[\Override] const X = 1; }', [self::NO_MATCH]],
            'a declared constant does not end the composition check' => ['trait T { const A = 1; #[\Override] const B = 2; } class C { use T; const A = 1; }', ['C::B has #[\Override] attribute, but no matching parent constant exists']],
            'an unknown trait leaves the parent open' => ['class P { use T; } class C extends P { #[\Override] const X = 1; }', []],
            'an unknown parent keeps the search open' => ['interface K {} class C implements K, U { #[\Override] const X = 1; }', []],
            'every parent is searched' => ['interface I1 { const X = 1; } interface I2 {} class C implements I1, I2 { #[\Override] const X = 2; }', []],
            'an interface using a trait has no trait constants' => ['interface I { use T; } class C implements I { #[\Override] const X = 1; }', [self::NO_MATCH]],
        ];
    }

    /** @param list<string> $messages */
    #[DataProvider('sources')]
    #[Test]
    public function overrideReadsDeclarationsAndAncestryAsZendCompilesThem(string $source, array $messages): void
    {
        foreach ([false, true] as $budgeted) {
            self::assertSame($messages, self::checkOverride($source, $budgeted)[0], $budgeted ? 'with a budget' : 'without a budget');
        }
    }

    /**
     * Polls of the pass alone: one per statement and per node below it,
     * per imported name, per member it reads (the owner's, a parent's, a
     * class's while composing traits), and per parent it visits. A
     * missing poll is a slower cancellation; an extra one is work the
     * pass did not need.
     *
     * @return array<string, array{string, int}>
     */
    public static function budgetedSources(): array
    {
        return [
            'statements and their nodes' => ['$a = 1; f($b);', 8],
            'imports' => ['use A\B; use C\{D, E};', 5],
            'members of an owner without a parent' => ['class C { const Y = 1; #[\Override] const X = 1; public $p; }', 14],
            'members read while composing a trait' => ['trait T { const A = 1; #[\Override] const B = 2; } class C { use T; const A = 1; }', 27],
            'parents visited after an unknown one' => ['class P { const Y = 1; } class C extends P implements U { #[\Override] const X = 1; }', 16],
            'parents visited after an enum' => ['enum E {} class P { const Y = 1; } class C extends P implements E { #[\Override] const X = 1; }', 18],
        ];
    }

    #[DataProvider('budgetedSources')]
    #[Test]
    public function theBudgetIsPolledAtEveryStepOfTheCheck(string $source, int $polls): void
    {
        self::assertSame($polls, self::checkOverride($source, true)[1]);
    }

    /** @return array{list<string>, int} the messages and the polls */
    private static function checkOverride(string $source, bool $budgeted): array
    {
        $root = (new PhpParser())->parse('<?php ' . $source, new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php86))->ast;
        self::assertNotNull($root);
        $polls = 0;
        $bag = new DiagnosticBag();
        $budget = $budgeted ? new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$polls): bool {
            ++$polls;

            return false;
        }), $bag) : null;
        OverrideConstantRules::check($root, $bag, new SemanticContext(budget: $budget));

        return [array_column($bag->errors(), 'message'), $polls];
    }
}
