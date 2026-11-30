<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Expr\MethodCallNode;
use KaririCode\Parser\AST\Expr\StaticCallNode;

/**
 * Resolve every method target and infer its receiver-independent effects.
 *
 * Preconditions: loaded compiler-valid declarations and certified lexical
 * context; no ambient/destructor effects. Receiver-dependent bodies are denied.
 * Thread-safety: immutable configuration.
 * Side effects: none; no reflection or runtime invocation.
 * Example: a method returning a scalar or a by-value argument.
 * References: nominal dispatch and compositional procedure summaries.
 */
final readonly class InferredMethodEffects
{
    private MethodDispatchResolver $dispatch;

    public function __construct(
        private NominalTypeIndex $index,
        private MethodDispatchContext $context = new MethodDispatchContext(),
    ) {
        $this->dispatch = new MethodDispatchResolver($index);
    }

    /** @return non-empty-list<FunctionEffectSummary>|null */
    public function resolve(MethodCallNode|StaticCallNode $node, HeapFlowState $input): ?array
    {
        $targets = $this->targets($node, $input);

        if ($targets === null) {
            return null;
        }

        $summaries = [];

        foreach ($targets as $target) {
            $summary = AutomaticFunctionEffects::infer($target->declaration);

            if ($summary === null) {
                return null;
            }

            $summaries[] = $summary;
        }

        return $summaries;
    }

    public function receiverEffects(MethodCallNode $node, HeapFlowState $input): ?FunctionCallResult
    {
        $targets = $this->targets($node, $input);

        if ($targets === null || count($targets) !== 1) {
            return null;
        }

        return (new ReceiverMethodEffects($this->index))->evaluate(call: $node, target: $targets[0], input: $input);
    }

    /** @return non-empty-list<ResolvedMethod>|null */
    private function targets(MethodCallNode|StaticCallNode $node, HeapFlowState $input): ?array
    {
        if ($node instanceof StaticCallNode) {
            $target = $this->dispatch->staticCall($node, $this->context);

            return $target === null ? null : [$target];
        }

        $receiver = PhpExpressionTypes::localName($node->object());

        if ($receiver === null) {
            return null;
        }

        return $this->dispatch->instance(
            call: $node,
            receiver: $input->types->typeOf($receiver),
            context: $this->context,
        )?->targets;
    }
}
