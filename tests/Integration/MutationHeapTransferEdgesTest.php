<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\FunctionEffectSummary;
use KaririCode\Parser\Core\Semantic\FunctionParameterEffect;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Edges of PhpHeapTransfer that escaped mutants of the full gate showed
 * untested: proofs that name no class, accesses the analysis must not
 * follow (nullsafe chains, static properties, unknown receivers, objects
 * from several allocations), reference writes through unset() and
 * aliased arrays, and the values a return exposes.
 */
final class MutationHeapTransferEdgesTest extends TestCase
{
    /**
     * A proof naming only `\` names no class: the access is not resolved.
     *
     * @return array<string, array{string, string}>
     */
    public static function nameless(): array
    {
        return [
            'an allocation' => ['allocation', '$o = new C(); $o->p = 1;'],
            'a property read' => ['read', '$o = new C(); $o->p = 1; $x = $o->p;'],
            'a property reference' => ['reference', '$o = new C(); $o->p = 1; $r = &$o->p;'],
            'a property write' => ['property', '$o = new C(); $o->p = 1;'],
        ];
    }

    #[DataProvider('nameless')]
    #[Test]
    public function aProofThatNamesNoClassResolvesNothing(string $proof, string $source): void
    {
        $nameless = static fn(): string => '\\';
        $policy = new HeapTransferPolicy(
            allocationProof: $proof === 'allocation' ? $nameless : self::allocationProof(...),
            propertyProof: $proof === 'property' ? $nameless : self::exactOwner(...),
            readProof: $proof === 'read' ? $nameless : self::exactOwner(...),
            referenceProof: $proof === 'reference' ? $nameless : self::exactOwner(...),
        );

        self::assertTrue(self::analyse($source, $policy)->isInvalidated());
    }

    /**
     * Accesses whose memory location the analysis does not know: it gives
     * up on the state rather than guess one, and without a PHP warning.
     *
     * @return array<string, array{string}>
     */
    public static function unresolved(): array
    {
        return [
            'a reference to a property of an unknown object' => ['$r = &$o->p;'],
            'a property of an object from several allocations' => ['if ($c) { $o = new C(); } else { $o = new C(); } $x = $o->p;'],
            'a static property write' => ['$o = new C(); A::$p = 1;'],
            'a property write to an unknown receiver' => ['$o->p = 1;'],
            'a nested write to an unknown array' => ['$a[0][1] = 2;'],
            'a reference to an element of an unknown array in a mixed literal' => ['$x = [1]; $a = [...$x, &$u[0]];'],
            'a magic constant returned' => ['return __LINE__;'],
        ];
    }

    #[DataProvider('unresolved')]
    #[Test]
    public function anUnresolvedAccessInvalidatesTheState(string $source): void
    {
        self::assertTrue(self::analyse($source, self::policy())->isInvalidated());
    }

    #[Test]
    public function aNullsafeChainIsNotFollowed(): void
    {
        // The parser rejects both, and still builds their trees.
        foreach (['$o = new C(); $o->p = 1; $r = &$o?->p;', '$o = new C(); $o?->p = 1;'] as $source) {
            self::assertTrue(self::analyse($source, self::policy(), errors: true)->isInvalidated(), $source);
        }
    }

    #[Test]
    public function aPropertyWriteIntoAnArrayRegionIsNotResolved(): void
    {
        // The transfer allocates object regions only; a caller may start from an array one.
        $initial = HeapFlowState::empty()->allocate('$o', AbstractType::exactObject('C'), new HeapRegion(HeapRegionKind::Array_, 'array'));
        self::assertFalse($initial->isInvalidated());

        self::assertTrue(self::analyse('$o->p = 1;', self::policy(), initial: $initial)->isInvalidated());
    }

    #[Test]
    public function unsetDetachesEveryVariableItNames(): void
    {
        $state = self::analyse('$a = [1, 2]; $x = 1; $c = &$x; unset($a[0], $c); $c = \'a\'; $y = $x;', self::policy());

        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function aWriteAtCandidateKeysOfAnAliasedArrayIsNotGuessed(): void
    {
        $branch = 'if ($c) { $k = 0; } else { $k = 1; } $a[$k] = 3;';

        self::assertFalse(self::analyse('$a = [1, 2]; ' . $branch, self::policy())->isInvalidated());
        self::assertTrue(self::analyse('$a = [1, 2]; $b = &$a; ' . $branch, self::policy())->isInvalidated());
    }

    #[Test]
    public function returningASummarizedArrayExposesTheObjectsItHolds(): void
    {
        $policy = new HeapTransferPolicy(
            allocationProof: self::allocationProof(...),
            functionSummaryProof: static fn(FunctionCallNode $node): ?FunctionEffectSummary => $node->callee() instanceof NameNode && strtolower($node->callee()->name()) === '\\identity'
                ? new FunctionEffectSummary(parameters: [new FunctionParameterEffect(AbstractType::unknown())], returnType: AbstractType::unknown(), returnArgument: 0)
                : null,
        );
        $state = self::analyse('$o = new A(); $x = [$o]; return \\identity($x);', $policy, references: false);

        self::assertFalse($state->isInvalidated());
        $region = $state->points->pointsTo('$o')->singletonRegion();
        self::assertNotNull($region);
        self::assertTrue($state->escapes->mayEscape($region));
    }

    #[Test]
    public function anUntrackedReadOfAnUnknownElementBesideReferencesInvalidates(): void
    {
        // Element references only come from a tracking transfer; a state
        // holding them may still be continued without tracking.
        // After the branches, the first element may be an array of which no snapshot is known.
        $tracked = self::analyse('$x = 1; if ($c) { $a = [[1], &$x]; } else { $a = [2, &$x]; }', self::policy());
        self::assertFalse($tracked->isInvalidated());

        self::assertTrue(self::analyse('$y = $a[0];', self::policy(), references: false, initial: $tracked)->isInvalidated());
    }

    private static function policy(): HeapTransferPolicy
    {
        return new HeapTransferPolicy(
            allocationProof: self::allocationProof(...),
            propertyProof: self::exactOwner(...),
            readProof: self::exactOwner(...),
            referenceProof: self::exactOwner(...),
        );
    }

    private static function allocationProof(NewNode $node): ?string
    {
        $class = $node->class_();

        return $class instanceof NameNode && $node->arguments() === [] ? $class->name() : null;
    }

    private static function exactOwner(PropertyAccessNode $node, AbstractType $receiver): ?string
    {
        return $receiver->exactClass();
    }

    private static function analyse(string $source, HeapTransferPolicy $policy, bool $references = true, bool $errors = false, ?HeapFlowState $initial = null): HeapFlowState
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $parsed = (new PhpParser())->parse('<?php ' . $source);
            self::assertSame($errors, $parsed->hasErrors(), $source);
            self::assertInstanceOf(BlockNode::class, $parsed->ast);
            $graph = ControlFlowBuilder::build($parsed->ast);
            self::assertNotNull($graph);
            $states = DataFlowSolver::solve(graph: $graph, domain: new PhpHeapTransfer(scopeId: 'edges', policy: $policy, trackLocalReferences: $references), initial: $initial ?? HeapFlowState::empty());
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings, $source);
        self::assertNotNull($states);
        self::assertArrayHasKey($graph->exit, $states);

        return $states[$graph->exit];
    }
}
