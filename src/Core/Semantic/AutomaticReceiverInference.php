<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Stmt\BlockNode;

/**
 * Opt-in receiver inference using the existing product heap domain and CFG.
 *
 * Preconditions: compiler-valid loaded declarations, ordinary enabled native
 * predicates and absence of ambient/destructor/rebinding effects as required
 * by the heap domain. No assumptions about unknown subclasses.
 * Thread-safety: immutable configuration.
 * Side effects: none; no source execution or reflection.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\CallGraphBuilder;
 *
 * $code = <<<'PHP'
 * <?php
 * final class Mailer { public function send(): void {} }
 * function notify(bool $paid): void { $mailer = new Mailer(); if ($paid) { $mailer->send(); } }
 * PHP;
 * $unit = (new PhpParser())->parse($code)->ast;
 * assert($unit instanceof BlockNode);
 *
 * $graph = CallGraphBuilder::fromUnit($unit, inferReceivers: true);
 * assert($graph !== null);
 * assert($graph->calleesOf('notify') === ['mailer::send']);
 * ```
 *
 * References: flow-sensitive abstract interpretation and call graphs.
 *
 * @experimental
 */
final readonly class AutomaticReceiverInference
{
    public function __construct(private NominalTypeIndex $index) {}

    public function analyse(CallGraphCallable $caller): ?ReceiverFlowIndex
    {
        $body = $caller->node->body();

        if (!$body instanceof BlockNode || !ControlFlowFunctionEffects::conditionalBody($body)) {
            return null;
        }

        $graph = ControlFlowBuilder::build($body);
        $initial = ReceiverEntryState::build($caller, $this->index);

        if ($graph === null || $initial === null || count($graph->vertices) > 256) {
            return null;
        }

        $states = DataFlowSolver::solve(
            graph: $graph,
            domain: new PhpHeapTransfer($caller->key, $this->policy($caller)),
            initial: $initial,
            options: new DataFlowOptions(maxSteps: 2048),
        );

        return $states === null ? null : ReceiverFlowIndex::fromStates($graph, $states);
    }

    private function policy(CallGraphCallable $caller): HeapTransferPolicy
    {
        $context = $caller->context;
        $allocation = new ReceiverAllocationProof($this->index, $context);

        return new HeapTransferPolicy(
            allocationProof: $allocation->resolve(...),
            declaredProperties: DeclaredPropertyResolver::fromIndex($this->index, $context->scope),
            inferredMethods: new InferredMethodEffects($this->index, $context),
            predicates: new PredicateRefiner(new NominalPredicateRefinement($this->index, $context->names)),
            constructors: new ReceiverConstructorEffects($this->index, $context),
        );
    }
}
