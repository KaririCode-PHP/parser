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
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AutomaticReceiverInference;
 * use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
 * use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
 * use KaririCode\Parser\Core\Semantic\ReceiverInferenceProof;
 *
 * $source = '<?php final class Cart { function total() {} }'
 *     . ' function checkout(Cart $cart) { $cart->total(); }';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $classes = LexicalContextIndex::fromBlock($ast);
 * assert($classes !== null);
 * $checkout = $classes->callables['checkout'];
 * $call = $checkout->node->body()?->children()[0]->children()[0];
 * assert($call instanceof MethodCallNode);
 *
 * $inference = new AutomaticReceiverInference(NominalTypeIndex::fromLexicalIndex($classes));
 * $proof = new ReceiverInferenceProof($inference);
 *
 * assert($proof->resolve($call, $checkout)?->exactClass() === 'cart');
 * ```
 *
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
