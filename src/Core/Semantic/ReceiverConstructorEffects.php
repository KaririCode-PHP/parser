<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Enum\Visibility;

/**
 * Interprets a restricted public constructor on a newly allocated receiver.
 *
 * Preconditions: compiler-valid loaded classes, no destructors or hidden
 * runtime effects, ordinary properties and independent assignment target.
 * Thread-safety: immutable configuration.
 * Side effects: none; rejects incomplete constructor interpretation.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\NewNode;
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
 * use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
 * use KaririCode\Parser\Core\Semantic\ReceiverConstructorEffects;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $source = '<?php class Account { private int $id;'
 *     . ' function __construct(int $id) { $this->id = $id; } } new Account(1);';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $classes = LexicalContextIndex::fromBlock($ast);
 * assert($classes !== null);
 * $new = $ast->children()[1]->children()[0];
 * assert($new instanceof NewNode);
 *
 * $effects = new ReceiverConstructorEffects(NominalTypeIndex::fromLexicalIndex($classes));
 * $region = new HeapRegion(HeapRegionKind::Object_, 'bank.php:3');
 * $state = $effects->allocate($new, HeapFlowState::empty(), '$account', $region);
 *
 * assert($state?->types->typeOf('$account')->exactClass() === 'account');
 * ```
 *
 * References: allocation-site and constructor effect analysis.
 *
 * @experimental
 */
final readonly class ReceiverConstructorEffects
{
    public function __construct(
        private NominalTypeIndex $index,
        private MethodDispatchContext $context = new MethodDispatchContext(),
    ) {}

    public function allocate(NewNode $node, HeapFlowState $input, string $target, HeapRegion $region): ?HeapFlowState
    {
        $class = (new ReceiverAllocationProof($this->index, $this->context))->constructorClass($node);

        if ($class === null || !self::independent($input, $target)) {
            return null;
        }

        $constructor = $this->constructor($class);

        if ($constructor === null) {
            return null;
        }

        $parameters = ReceiverMethodArguments::captureNodes(args: $node->arguments(), method: $constructor->declaration, input: $input);

        if ($parameters === null) {
            return null;
        }

        $state = $input->allocate(name: $target, type: AbstractType::exactObject($class), region: $region);

        if ($state->isInvalidated() || $state->points->uniqueObjectRegion($target) === null) {
            return null;
        }

        return $this->initialize(state: $state, receiver: $target, constructor: $constructor, parameters: $parameters);
    }

    private static function independent(HeapFlowState $state, string $target): bool
    {
        return !$state->isInvalidated() && count($state->types->aliasRelations()->affectedByWrite($target)) === 1
            && !$state->arrays->hasPendingBacking($target);
    }

    private function constructor(string $class): ?ResolvedMethod
    {
        $lookup = new MethodLookup($this->index);
        $lineage = $lookup->lineage($class);

        if ($lineage === null) {
            return null;
        }

        $constructor = $lookup->select(lineage: $lineage, method: '__construct');

        if ($constructor === null || $constructor->declaration->visibility() !== Visibility::Public || $constructor->declaration->isStatic()) {
            return null;
        }

        return $constructor;
    }

    /** @param array<string, HeapCell> $parameters */
    private function initialize(HeapFlowState $state, string $receiver, ResolvedMethod $constructor, array $parameters): ?HeapFlowState
    {
        $frame = new ReceiverMethodFrame(
            receiver: $receiver,
            object: new HeapCell($state->types->typeOf($receiver), $state->points->pointsTo($receiver)),
            properties: DeclaredPropertyResolver::fromIndex($this->index, $constructor->owner),
            parameters: $parameters,
        );
        $result = (new ReceiverMethodExecution($this->index))->execute(frame: $frame, target: $constructor, input: $state);

        return $result === null || $result->mayThrow ? null : $result->state;
    }
}
