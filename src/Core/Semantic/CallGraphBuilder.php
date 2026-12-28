<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\NodeKind;

/**
 * Bounded syntactic dependency index for global functions and nominal methods.
 *
 * Preconditions: declarations are compiler-valid and loaded as certified;
 * method receivers are unknown unless independently proved.
 * Thread-safety: local to one build.
 * Side effects: invokes optional receiver proof; never executes source.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\CallGraphBuilder;
 *
 * $code = '<?php function checkout() { charge(); } function charge() {}';
 * $unit = (new PhpParser())->parse($code)->ast;
 * assert($unit instanceof BlockNode);
 *
 * $graph = CallGraphBuilder::fromUnit($unit);
 * assert($graph !== null && $graph->calleesOf('checkout') === ['charge']);
 * assert($graph->callersOf('charge') === ['checkout']);
 * ```
 *
 * References: interprocedural may-call graphs.
 *
 * @experimental
 */
final class CallGraphBuilder
{
    private const int MAX_CALLABLES = 256;
    private const int MAX_NODES = 8192;
    private const int MAX_SITES = 1024;

    private int $remainingNodes = self::MAX_NODES;
    private int $remainingSites = self::MAX_SITES;

    private function __construct(private readonly CallGraphTargetResolver $resolver) {}

    /**
     * @param array<string, FunctionNode> $functions canonical global names
     * @param (\Closure(MethodCallNode, CallGraphCallable): ?AbstractType)|null $receiverProof
     */
    public static function build(array $functions, ?NominalTypeIndex $nominal = null, ?\Closure $receiverProof = null): ?InterproceduralCallGraph
    {
        $callables = self::callables($functions, $nominal);

        if ($callables === null) {
            return null;
        }

        return (new self(new CallGraphTargetResolver($nominal, $receiverProof)))->scan($callables);
    }

    /** @param (\Closure(MethodCallNode, CallGraphCallable): ?AbstractType)|null $receiverProof */
    public static function fromUnit(BlockNode $unit, ?\Closure $receiverProof = null, bool $inferReceivers = false): ?InterproceduralCallGraph
    {
        $lexical = LexicalContextIndex::fromBlock($unit);

        if ($lexical === null) {
            return null;
        }

        $nominal = NominalTypeIndex::fromLexicalIndex($lexical);

        if ($inferReceivers && $receiverProof === null) {
            $receiverProof = (new ReceiverInferenceProof(new AutomaticReceiverInference($nominal)))->resolve(...);
        }

        return (new self(new CallGraphTargetResolver($nominal, $receiverProof)))->scan($lexical->callables);
    }

    /**
     * @param array<string, FunctionNode> $functions
     * @return array<string, CallGraphCallable>|null
     */
    private static function callables(array $functions, ?NominalTypeIndex $nominal): ?array
    {
        $callables = [];

        foreach ($functions as $name => $function) {
            if ($name !== strtolower($function->name()) || $name === '' || count($callables) >= self::MAX_CALLABLES) {
                return null;
            }

            $callables[$name] = new CallGraphCallable($name, $function);
        }

        foreach ($nominal?->declarations() ?? [] as $owner) {
            if (!self::addMethods($owner, $callables)) {
                return null;
            }
        }

        return $callables;
    }

    /** @param array<string, CallGraphCallable> $callables */
    private static function addMethods(NominalDeclaration $owner, array &$callables): bool
    {
        if (!$owner->node instanceof ClassNode) {
            return true;
        }

        if (count($owner->node->members()) > self::MAX_CALLABLES) {
            return false;
        }

        $context = new MethodDispatchContext(names: $owner->context, scope: $owner->name, calledClass: $owner->node->isFinal() ? $owner->name : null);

        foreach ($owner->node->members() as $member) {
            if (!$member instanceof MethodNode || $member->body() === null) {
                continue;
            }

            $key = $owner->name . '::' . strtolower($member->name());

            if (isset($callables[$key]) || count($callables) >= self::MAX_CALLABLES) {
                return false;
            }

            $callables[$key] = new CallGraphCallable(key: $key, node: $member, context: $context);
        }

        return true;
    }

    /** @param array<string, CallGraphCallable> $callables */
    private function scan(array $callables): ?InterproceduralCallGraph
    {
        $sites = [];

        foreach ($callables as $key => $caller) {
            $calls = $this->body($caller, $callables);

            if ($calls === null) {
                return null;
            }

            $sites[$key] = $calls;
        }

        return new InterproceduralCallGraph($sites);
    }

    /**
     * @param array<string, CallGraphCallable> $callables
     * @return list<CallGraphSite>|null
     */
    private function body(CallGraphCallable $caller, array $callables): ?array
    {
        $body = $caller->node->body();

        if ($body === null) {
            return [];
        }

        $pending = [$body];
        $sites = [];

        while ($pending !== []) {
            $node = array_pop($pending);

            if (--$this->remainingNodes < 0) {
                return null;
            }

            if (self::isSite($node)) {
                if (--$this->remainingSites < 0) {
                    return null;
                }

                $sites[] = new CallGraphSite($node, $this->indexedTargets(node: $node, caller: $caller, callables: $callables));
            }

            if (!self::nestedScope($node)) {
                array_push($pending, ...array_reverse($node->children()));
            }

            if (count($pending) > $this->remainingNodes) {
                return null;
            }
        }

        return $sites;
    }

    /**
     * @param array<string, CallGraphCallable> $callables
     * @return list<string>
     */
    private function indexedTargets(Node $node, CallGraphCallable $caller, array $callables): array
    {
        $targets = $this->resolver->targets($node, $caller);

        foreach ($targets as $target) {
            if (!isset($callables[$target])) {
                return [];
            }
        }

        return $targets;
    }

    private static function isSite(Node $node): bool
    {
        return match ($node->kind()) {
            NodeKind::FunctionCall, NodeKind::MethodCall, NodeKind::NullsafeMethodCall, NodeKind::StaticCall,
            NodeKind::New_, NodeKind::Eval_, NodeKind::Include_ => true,
            default => self::nestedScope($node),
        };
    }

    private static function nestedScope(Node $node): bool
    {
        return match ($node->kind()) {
            NodeKind::Closure, NodeKind::ArrowFunction, NodeKind::Function_, NodeKind::Method,
            NodeKind::Class_, NodeKind::Interface_, NodeKind::Trait_, NodeKind::Enum_ => true,
            default => false,
        };
    }
}
