<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;

/**
 * Resolves explicit calls without assuming an open-world receiver set.
 *
 * Preconditions: optional proof certifies all possible receiver classes at
 * the supplied site in every invocation of its enclosing declaration.
 * Thread-safety: immutable configuration.
 * Side effects: invokes only the optional proof callback.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\FunctionNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\CallGraphCallable;
 * use KaririCode\Parser\Core\Semantic\CallGraphTargetResolver;
 *
 * $code = '<?php function checkout() { \charge(); }';
 * $function = (new PhpParser())->parse($code)->ast?->children()[0];
 * assert($function instanceof FunctionNode);
 * $call = $function->body()?->children()[0]->children()[0];
 * assert($call !== null);
 *
 * $resolver = new CallGraphTargetResolver(null, null);
 * assert($resolver->targets($call, new CallGraphCallable('checkout', $function)) === ['charge']);
 * ```
 *
 * References: nominal dispatch and conservative call graph construction.
 *
 * @experimental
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
        $name = LexicalFunctionResolver::resolve($node, $caller->lexical);

        return $name === null ? [] : [$name];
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
