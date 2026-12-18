<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\MethodCallNode;

/**
 * Per-build adapter that lazily analyses each enclosing callable once.
 *
 * Preconditions: graph visits a callable's sites together; inference is
 * explicitly enabled by a consumer accepting its proof obligations.
 * Thread-safety: isolated per graph build.
 * Side effects: private last-callable cache only.
 * Example: multiple calls in one body reuse the same converged flow states.
 * References: flow-sensitive receiver discovery.
 *
 * @experimental
 */
final class ReceiverInferenceProof
{
    private ?CallGraphCallable $last = null;
    private ?ReceiverFlowIndex $facts = null;

    public function __construct(private readonly AutomaticReceiverInference $inference) {}

    public function resolve(MethodCallNode $node, CallGraphCallable $caller): ?AbstractType
    {
        if ($this->last !== $caller) {
            $this->last = $caller;
            $this->facts = $this->inference->analyse($caller);
        }

        return $this->facts?->cellOf($node)?->type;
    }
}
