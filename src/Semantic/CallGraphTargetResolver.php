<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\MethodNode;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;

/**
 * Resolves explicit calls without assuming an open-world receiver set.
 *
 * Preconditions: optional proof certifies all possible receiver classes at
 * the supplied site in every invocation of its enclosing declaration.
 * Thread-safety: immutable configuration.
 * Side effects: invokes only the optional proof callback.
 * Example: exact receiver alternatives resolve to two overriding bodies.
 * References: nominal dispatch and conservative call graph construction.
 */
final readonly class CallGraphTargetResolver
{
    private ?MethodDispatchResolver $dispatch;

    /** @param (\Closure(Expr\MethodCallNode, CallGraphCallable): ?AbstractType)|null $receiverProof */
    public function __construct(?NominalTypeIndex $index, private ?\Closure $receiverProof)
    {
        $this->dispatch = $index === null ? null : new MethodDispatchResolver($index);
    }

    /** @return list<string> */
    public function targets(Node $node, CallGraphCallable $caller): array
    {
        if ($node instanceof Expr\FunctionCallNode) {
            return self::functions($node, $caller);
        }

        if ($node instanceof Expr\StaticCallNode) {
            $target = $this->dispatch?->staticCall($node, $caller->context);

            return $target === null ? [] : [$target->key()];
        }

        return $node instanceof Expr\MethodCallNode ? $this->instance($node, $caller) : [];
    }

    /** @return list<string> */
    private static function functions(Expr\FunctionCallNode $node, CallGraphCallable $caller): array
    {
        $name = TransitiveFunctionEffects::qualifiedName($node);

        if ($name !== null) {
            return [$name];
        }

        $callee = $node->callee();

        if ($caller->lexical === null || !$callee instanceof Expr\NameNode || $callee->attribute('parenthesized') === true) {
            return [];
        }

        $candidates = $caller->lexical->functionCandidates($callee->name());

        return count($candidates) === 1 ? $candidates : [];
    }

    /** @return list<string> */
    private function instance(Expr\MethodCallNode $node, CallGraphCallable $caller): array
    {
        $receiver = $this->receiver($node, $caller);

        if ($receiver === null || $this->dispatch === null) {
            return [];
        }

        $result = $this->dispatch->instance(call: $node, receiver: $receiver, context: $caller->context);

        if ($result === null) {
            return [];
        }

        $targets = [];

        foreach ($result->targets as $target) {
            $targets[$target->key()] = true;
        }

        return array_keys($targets);
    }

    private function receiver(Expr\MethodCallNode $node, CallGraphCallable $caller): ?AbstractType
    {
        $called = $caller->context->calledClass;

        if ($called !== null && $caller->node instanceof MethodNode && !$caller->node->isStatic() && ReceiverMethodFrame::isThis($node->object())) {
            return AbstractType::exactObject($called);
        }

        $proof = $this->receiverProof;

        return $proof === null ? null : $proof($node, $caller);
    }
}
