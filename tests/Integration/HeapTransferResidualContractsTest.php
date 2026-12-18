<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\ArrayKeyPresence;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\FunctionEffectSummary;
use KaririCode\Parser\Core\Semantic\FunctionParameterEffect;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HeapTransferResidualContractsTest extends TestCase
{
    #[Test]
    public function certifiedCallsDistinguishNormalAndExceptionalEdges(): void
    {
        $integer = AbstractType::of(Kind::Integer);
        $false = AbstractType::of(Kind::False_);
        $policy = new HeapTransferPolicy(functionSummaryProof: static function (FunctionCallNode $node) use ($integer, $false): ?FunctionEffectSummary {
            $callee = $node->callee();
            if (!$callee instanceof NameNode) {
                return null;
            }

            return match ($callee->name()) {
                'safe' => new FunctionEffectSummary(parameters: [new FunctionParameterEffect($integer, $false)], returnType: $integer, mayThrow: false),
                'risky' => new FunctionEffectSummary(parameters: [new FunctionParameterEffect($integer, $false)], returnType: $integer, mayThrow: true),
                default => null,
            };
        });
        $domain = new PhpHeapTransfer(scopeId: 'calls', policy: $policy);
        $base = HeapFlowState::empty()->assign('$x', $integer, PointsToSet::nonHeap());
        foreach (['safe($x);', '$y = safe($x);', 'return safe($x);'] as $source) {
            self::assertNull($domain->transfer(self::node($source), $base, FlowEdgeKind::Exception));
        }

        $assigned = self::step('$y = safe($x);', $base, $domain);
        self::assertFalse($assigned->isInvalidated());
        self::assertTrue($assigned->types->typeOf('$x')->equivalent($false));
        self::assertTrue($assigned->types->typeOf('$y')->equivalent($integer));
        self::assertTrue($base->types->typeOf('$x')->equivalent($integer));

        foreach (['risky($x);', '$y = risky($x);', 'return risky($x);', 'unknown($x);', '$y += safe($x);'] as $source) {
            $exception = $domain->transfer(self::node($source), $base, FlowEdgeKind::Exception);
            self::assertInstanceOf(HeapFlowState::class, $exception);
            self::assertTrue($exception->isInvalidated());
        }
    }

    #[Test]
    public function finiteKeyWritesJoinAlternativesAndRejectReferencesOrMissingOwner(): void
    {
        $domain = new PhpHeapTransfer(scopeId: 'finite', trackLocalReferences: true);
        $base = self::step('$a = [1, 2, 3];', HeapFlowState::empty(), $domain);
        $base = $base->withTypes($base->types->assign('$k', AbstractType::of(Kind::Integer), [0, 1]));
        $written = self::step('$a[$k] = false;', $base, $domain);
        self::assertFalse($written->isInvalidated());
        $snapshot = $written->arrays->valueOf('$a');
        self::assertNotNull($snapshot);
        $joined = AbstractType::of(Kind::Integer, Kind::False_);
        self::assertTrue($snapshot->read(0)?->type->equivalent($joined) === true);
        self::assertTrue($snapshot->read(1)?->type->equivalent($joined) === true);
        self::assertTrue($snapshot->read(2)?->type->equivalent(AbstractType::of(Kind::Integer)) === true);
        $read = self::step('$result = $a[$k];', $written, $domain);
        self::assertFalse($read->isInvalidated());
        self::assertTrue($read->types->typeOf('$result')->equivalent($joined));
        self::assertTrue(self::step('$missing[$k] = false;', $base, $domain)->isInvalidated());

        $referenced = self::step('$r = &$a[0];', $base, $domain);
        self::assertFalse($referenced->isInvalidated());
        self::assertTrue(self::step('$a[$k] = false;', $referenced, $domain)->isInvalidated());
        $aliased = self::step('$alias = &$a;', $base, $domain);
        self::assertFalse($aliased->isInvalidated());
        self::assertTrue(self::step('$a[$k] = false;', $aliased, $domain)->isInvalidated());
    }

    #[Test]
    public function openWritesRespectKeyTypeAndDoNotInventRequiredKeys(): void
    {
        $domain = new PhpHeapTransfer('open');
        $base = self::step('$a = [1, \'label\' => 2];', HeapFlowState::empty(), $domain);
        $int = $base->assign('$k', AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
        $written = self::step('$a[$k] = false;', $int, $domain);
        self::assertFalse($written->isInvalidated());
        $snapshot = $written->arrays->valueOf('$a');
        self::assertNotNull($snapshot);
        self::assertSame(ArrayKeyPresence::Required, $snapshot->presence(0));
        self::assertSame(ArrayKeyPresence::Optional, $snapshot->presence(99));
        self::assertSame(ArrayKeyPresence::Absent, $snapshot->presence('missing'));
        self::assertTrue($snapshot->read('label')?->type->equivalent(AbstractType::of(Kind::Integer)) === true);
        $mixed = $base->assign('$k', AbstractType::of(Kind::Integer, Kind::String_), PointsToSet::nonHeap());
        $mixedWrite = self::step('$a[$k] = false;', $mixed, $domain);
        self::assertFalse($mixedWrite->isInvalidated());
        $mixedShape = $mixedWrite->arrays->valueOf('$a');
        self::assertNotNull($mixedShape);
        self::assertSame(ArrayKeyPresence::Optional, $mixedShape->presence('missing'));
        $bad = $base->assign('$k', AbstractType::of(Kind::Float_), PointsToSet::nonHeap());
        self::assertTrue(self::step('$a[$k] = false;', $bad, $domain)->isInvalidated());
        self::assertTrue(self::step('$a[] = false;', $int, $domain)->isInvalidated());
        self::assertTrue(self::step('$missing[$k] = false;', $int, $domain)->isInvalidated());
    }

    #[Test]
    public function referenceUnpackingRequiresExplicitTrackingButPlainSpreadDoesNot(): void
    {
        $enabled = new PhpHeapTransfer(scopeId: 'references', trackLocalReferences: true);
        $disabled = new PhpHeapTransfer('references');
        $base = self::step('$a = [7];', HeapFlowState::empty(), $enabled);
        $plain = self::step('$b = [...$a];', $base, $disabled);
        self::assertFalse($plain->isInvalidated());
        self::assertTrue($plain->arrays->valueOf('$b')?->read(0)?->type->equivalent(AbstractType::of(Kind::Integer)) === true);
        $live = self::step('$r = &$a[0];', $base, $enabled);
        self::assertFalse($live->isInvalidated());
        self::assertTrue(self::step('$b = [...$a];', $live, $disabled)->isInvalidated());
        $copied = self::step('$b = [...$a];', $live, $enabled);
        self::assertFalse($copied->isInvalidated());
        $updated = self::step('$b[0] = false;', $copied, $enabled);
        self::assertFalse($updated->isInvalidated());
        self::assertTrue($updated->types->typeOf('$r')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($updated->arrays->valueOf('$a')?->read(0)?->type->equivalent(AbstractType::of(Kind::False_)) === true);
    }

    #[Test]
    public function referenceBearingArrayCopiesRequireTrackingOnEveryCopyPath(): void
    {
        $enabled = new PhpHeapTransfer(scopeId: 'copy-policy', trackLocalReferences: true);
        $disabled = new PhpHeapTransfer('copy-policy');
        $base = self::step('$a = [7];', HeapFlowState::empty(), $enabled);
        $base = self::step('$r = &$a[0];', $base, $enabled);
        $base = self::step('$dest = [];', $base, $enabled);
        self::assertFalse($base->isInvalidated());

        foreach (['$b = $a;', '$b = [$a];', '$dest[0] = $a;'] as $source) {
            self::assertTrue(self::step($source, $base, $disabled)->isInvalidated(), $source);
            self::assertFalse(self::step($source, $base, $enabled)->isInvalidated(), $source);
        }

        self::assertTrue($base->types->typeOf('$r')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($base->arrays->valueOf('$a')?->hasReferences() === true);
    }

    #[Test]
    public function referenceBearingSubarrayExtractionRequiresTracking(): void
    {
        $enabled = new PhpHeapTransfer(scopeId: 'extract-policy', trackLocalReferences: true);
        $disabled = new PhpHeapTransfer('extract-policy');
        $base = self::step('$a = [[7], [false]];', HeapFlowState::empty(), $enabled);
        $base = self::step('$r = &$a[0][0];', $base, $enabled);
        self::assertFalse($base->isInvalidated());

        self::assertTrue(self::step('$b = $a[0];', $base, $disabled)->isInvalidated());
        $copied = self::step('$b = $a[0];', $base, $enabled);
        self::assertFalse($copied->isInvalidated());
        self::assertTrue($copied->arrays->valueOf('$b')?->hasReferences() === true);

        $plain = self::step('$b = $a[1];', $base, $disabled);
        self::assertFalse($plain->isInvalidated());
        self::assertTrue($plain->arrays->valueOf('$b')?->read(0)?->type->equivalent(AbstractType::of(Kind::False_)) === true);
    }

    #[Test]
    public function plainArrayCopiesRemainAvailableWithoutTracking(): void
    {
        $domain = new PhpHeapTransfer('plain-copy-policy');
        $base = self::step('$a = [[7]];', HeapFlowState::empty(), $domain);
        $base = self::step('$dest = [];', $base, $domain);

        foreach (['$b = $a;', '$b = [$a];', '$b = $a[0];', '$dest[0] = $a;'] as $source) {
            self::assertFalse(self::step($source, $base, $domain)->isInvalidated(), $source);
        }
    }

    #[Test]
    public function unsupportedValueAndReferenceOperandsFailClosed(): void
    {
        $domain = new PhpHeapTransfer(scopeId: 'guards', trackLocalReferences: true);
        $base = self::step('$x = 1;', HeapFlowState::empty(), $domain);
        foreach (['$y = $x + 1;', '$y += 1;', '$y = unknown();', '$GLOBALS[\'x\'] = 1;', '$r = &$GLOBALS[\'x\'];', 'unset($GLOBALS[\'x\']);'] as $source) {
            $result = self::step($source, $base, $domain);
            self::assertTrue($result->isInvalidated(), $source);
            self::assertTrue($result->types->typeOf('$x')->isUnknown());
        }

        self::assertTrue($base->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
    }

    private static function step(string $source, HeapFlowState $input, PhpHeapTransfer $domain): HeapFlowState
    {
        $result = $domain->transfer(self::node($source), $input, FlowEdgeKind::Next);
        self::assertInstanceOf(HeapFlowState::class, $result);

        return $result;
    }

    private static function node(string $source): Node
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertNotNull($parsed->ast);
        $nodes = $parsed->ast->children();
        self::assertCount(1, $nodes);

        return $nodes[0];
    }
}
