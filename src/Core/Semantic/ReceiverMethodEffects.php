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
 * Example: a setter returning the original receiver.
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
