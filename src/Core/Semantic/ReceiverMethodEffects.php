<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\MethodCallNode;

/**
 * Interprets bounded receiver-dependent methods in the caller's abstract heap.
 *
 * Preconditions: exact dispatch, certified loaded declarations and absence of
 * ambient/destructor effects. Only independent unique object regions qualify.
 * Thread-safety: immutable configuration.
 * Side effects: none; no source execution or partial state publication.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
 * use KaririCode\Parser\Core\Semantic\MethodDispatchResolver;
 * use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
 * use KaririCode\Parser\Core\Semantic\ReceiverMethodEffects;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $source = '<?php class A { public $x; function set() { $this->x = 1; return $this; } } $a->set();';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $classes = LexicalContextIndex::fromBlock($ast);
 * assert($classes !== null);
 * $index = NominalTypeIndex::fromLexicalIndex($classes);
 * $call = $ast->children()[1]->children()[0];
 * assert($call instanceof MethodCallNode);
 * $state = HeapFlowState::empty()->allocate(
 *     '$a',
 *     AbstractType::exactObject('A'),
 *     new HeapRegion(HeapRegionKind::Object_, 'a.php:1'),
 * );
 * $target = (new MethodDispatchResolver($index))
 *     ->instance($call, $state->types->typeOf('$a'))?->targets[0];
 * assert($target !== null);
 *
 * $result = (new ReceiverMethodEffects($index))->evaluate($call, $target, $state);
 *
 * assert($result?->cell->type->exactClass() === 'a');   // the fluent setter returns the receiver
 * ```
 *
 * References: context-sensitive abstract transfer and nominal visibility.
 *
 * @experimental
 */
final readonly class ReceiverMethodEffects
{
    public function __construct(private NominalTypeIndex $index) {}

    public function evaluate(MethodCallNode $call, ResolvedMethod $target, HeapFlowState $input): ?FunctionCallResult
    {
        $frame = $this->frame(call: $call, target: $target, input: $input);

        return $frame === null ? null : (new ReceiverMethodExecution($this->index))->execute(frame: $frame, target: $target, input: $input);
    }

    private function frame(MethodCallNode $call, ResolvedMethod $target, HeapFlowState $input): ?ReceiverMethodFrame
    {
        $receiver = PhpExpressionTypes::localName($call->object());

        if ($receiver === null || $target->declaration->isStatic() || $target->calledClass === null) {
            return null;
        }

        $region = $input->points->uniqueObjectRegion($receiver);

        if ($region === null || $input->escapes->mayEscape($region) || $input->types->typeOf($receiver)->exactClass() !== $target->calledClass) {
            return null;
        }

        $parameters = ReceiverMethodArguments::capture(call: $call, method: $target->declaration, input: $input);

        if ($parameters === null) {
            return null;
        }

        return new ReceiverMethodFrame(
            receiver: $receiver,
            object: new HeapCell(AbstractType::exactObject($target->calledClass), PointsToSet::region($region)),
            properties: DeclaredPropertyResolver::fromIndex($this->index, $target->owner),
            parameters: $parameters,
        );
    }
}
