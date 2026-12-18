<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Expr\ArgumentPlaceholderNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\NamedArgumentNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\AbstractTypeKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\FunctionFlowPath;
use KaririCode\Parser\Core\Semantic\FunctionInferenceFrame;
use KaririCode\Parser\Core\Semantic\InferredFunctionValue;
use KaririCode\Parser\Core\Semantic\OverrideConstantRules;
use KaririCode\Parser\Core\Semantic\PartialSignatureLayout;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\SemanticContext;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SemanticLimitAndLayoutContractTest extends TestCase
{
    #[Test]
    public function defaultRecoveryBudget(): void
    {
        self::assertSame(50, (new ErrorRecovery())->remainingBudget());
        self::assertSame(50, (new ParseConfig())->errorBudget);
    }

    #[Test]
    public function pathRejectsSelfAndPreviouslyVisitedVertices(): void
    {
        $frame = FunctionInferenceFrame::fromParameters([]);
        self::assertNotNull($frame);
        $value = new InferredFunctionValue(AbstractType::of(AbstractTypeKind::Integer));
        $changed = $frame->assign('$x', $value);
        self::assertNotNull($changed);
        $first = new FunctionFlowPath(3, $frame);
        self::assertNull($first->advance(3, $changed));
        $second = $first->advance(7, $changed);
        self::assertNotNull($second);
        self::assertSame(7, $second->vertex);
        self::assertSame($changed, $second->frame);
        self::assertNull($second->advance(3, $frame));
        $third = $second->advance(11, $frame);
        self::assertNotNull($third);
        self::assertNull($third->advance(3, $changed));
        self::assertNull($third->advance(7, $changed));
        self::assertNotNull($first->advance(7, $changed));
    }

    private static function parameter(string $name, bool $variadic = false, bool $byRef = false, ?Node $default = null): ParamNode
    {
        return new ParamNode(type: null, name: $name, default: $default, variadic: $variadic, byRef: $byRef, visibility: null, isReadonly: false, hooks: [], nodeSpan: Span::zero());
    }

    #[Test]
    public function partialLayoutPreservesNamedRequiredAndVariadicContracts(): void
    {
        $span = Span::zero();
        $hole = new ArgumentPlaceholderNode($span);
        $value = new LiteralNode(TokenKind::LiteralInteger, '1', $span);
        $x = self::parameter('x');
        $y = self::parameter('y', default: $value);
        $rest = self::parameter('rest', variadic: true);
        self::assertNull(PartialSignatureLayout::violation([$x, $y], [$hole], null));
        self::assertNull(PartialSignatureLayout::violation([$x, $rest], [$hole, $value, $value], null));
        self::assertNull(PartialSignatureLayout::violation([$rest], [], null));
        self::assertNull(PartialSignatureLayout::violation([$x, $rest], [$hole, new NamedArgumentNode('arbitrary', $value, $span)], null));
        self::assertSame('unknown named parameter', PartialSignatureLayout::violation([$x], [new NamedArgumentNode('y', $hole, $span)], null));
        self::assertSame('too many arguments or placeholders', PartialSignatureLayout::violation([$x], [$hole, $value], null));
        self::assertSame('parameter already supplied', PartialSignatureLayout::violation([$x], [$hole, new NamedArgumentNode('x', $value, $span)], null));
        self::assertSame('missing required parameter', PartialSignatureLayout::violation([$x, $y], [new NamedArgumentNode('y', $hole, $span)], null));
        self::assertSame('missing required parameter', PartialSignatureLayout::violation([$x], [], null));
        self::assertSame('named placeholder requires a known non-variadic parameter', PartialSignatureLayout::violation([$rest], [new NamedArgumentNode('rest', $hole, $span)], null));
        self::assertSame('captured expression cannot be passed by reference', PartialSignatureLayout::violation([self::parameter('x', byRef: true)], [$value], null));
        self::assertNull(PartialSignatureLayout::violation([self::parameter('x', byRef: true)], [$hole], null));
    }

    /** @return list<string> */
    private static function overrideMessages(string $source, PhpVersion $target = PhpVersion::Php86, bool $budgeted = false): array
    {
        $root = (new PhpParser())->parse('<?php ' . $source, new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php86))->ast;
        self::assertNotNull($root);
        $bag = new DiagnosticBag();
        $budget = $budgeted ? new ResourceBudget(new ResourceLimits(), $bag) : null;
        OverrideConstantRules::check($root, $bag, new SemanticContext(targetVersion: $target, budget: $budget));

        return array_column($bag->errors(), 'message');
    }

    #[Test]
    public function overrideDiagnosticsAreExactInBothExecutionPaths(): void
    {
        foreach ([false, true] as $budgeted) {
            self::assertSame(['Override on constants requires PHP 8.6'], self::overrideMessages('class C { #[\Override] const X = 1; }', PhpVersion::Php85, $budgeted));
            self::assertSame(['C::X has #[\Override] attribute, but no matching parent constant exists'], self::overrideMessages('class C { #[\Override] const X = 1; }', budgeted: $budgeted));
            self::assertSame([], self::overrideMessages('trait T { #[\Override] const X = 1; } class C { use T; const X = 2; }', budgeted: $budgeted));
            self::assertSame(['C::X has #[\Override] attribute, but no matching parent constant exists'], self::overrideMessages('trait T { #[\Override] const X = 1; } class C { use T; const Y = 2; }', budgeted: $budgeted));
            self::assertSame([], self::overrideMessages('trait T { const X = 1; } class P { use T; } class C extends P { #[\Override] const X = 2; }', budgeted: $budgeted));
            self::assertSame(['C::X has #[\Override] attribute, but no matching parent constant exists'], self::overrideMessages('trait T { private const X = 1; } class P { use T; } class C extends P { #[\Override] const X = 2; }', budgeted: $budgeted));
            self::assertSame([], self::overrideMessages('class P extends External {} class C extends P { #[\Override] const X = 2; }', budgeted: $budgeted));
            self::assertSame([], self::overrideMessages('trait T {} class C extends T { #[\Override] const X = 2; }', budgeted: $budgeted));
            self::assertSame([], self::overrideMessages('enum E { case X; } class C extends E { #[\Override] const X = 2; }', budgeted: $budgeted));
            self::assertSame([], self::overrideMessages('class C { #[\DelayedTargetValidation] #[\Override] const X = 1; }', PhpVersion::Php85, $budgeted), 'PHP 8.5 checks the target at run time');
            self::assertSame([], self::overrideMessages('use DelayedTargetValidation as D; enum E { #[D] #[\Override] case X; }', PhpVersion::Php85, $budgeted));
            self::assertSame(['Override on constants requires PHP 8.6'], self::overrideMessages('namespace N; class C { #[DelayedTargetValidation] #[\Override] const X = 1; }', PhpVersion::Php85, $budgeted), 'N\\DelayedTargetValidation is not PHP\'s');
            self::assertSame(['Override on constants requires PHP 8.6'], self::overrideMessages('class C { #[\DelayedTargetValidation] #[\Override] const X = 1; }', PhpVersion::Php84, $budgeted), 'PHP 8.4 has no DelayedTargetValidation');
            self::assertSame(['C::X has #[\Override] attribute, but no matching parent constant exists'], self::overrideMessages('class C { #[\DelayedTargetValidation] #[\Override] const X = 1; }', budgeted: $budgeted), 'PHP 8.6 checks the parent anyway');
        }
    }

    #[Test]
    public function ancestrySearchBoundaryDoesNotAssertAbsenceBeyondLimit(): void
    {
        $chain = 'class P0 {} ';
        for ($i = 1; $i <= 256; ++$i) {
            $chain .= 'class P' . $i . ' extends P' . ($i - 1) . ' {} ';
        }
        self::assertSame(['C::X has #[\Override] attribute, but no matching parent constant exists'], self::overrideMessages($chain . 'class C extends P255 { #[\Override] const X = 1; }'));
        self::assertSame([], self::overrideMessages($chain . 'class C extends P256 { #[\Override] const X = 1; }'));

        $interfaces = [];
        $source = '';
        for ($i = 0; $i < 257; ++$i) {
            $interfaces[] = 'I' . $i;
            $source .= 'interface I' . $i . ' {} ';
        }
        self::assertSame(['C::X has #[\Override] attribute, but no matching parent constant exists'], self::overrideMessages($source . 'class C implements ' . implode(',', array_slice($interfaces, 0, 256)) . ' { #[\Override] const X = 1; }'));
        self::assertSame([], self::overrideMessages($source . 'class C implements ' . implode(',', $interfaces) . ' { #[\Override] const X = 1; }'));
    }
}
