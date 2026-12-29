<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\ArrayLiteralNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
use KaririCode\Parser\Core\AST\Expr\StaticCallNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;

/**
 * Explicit external proof obligations for restricted heap transfers.
 *
 * Preconditions: allocation proof certifies an exact runtime class, a fresh
 * object, no hidden writes, destructor/callback effects or external exposure.
 * Property proof certifies a canonical declaring class, accessible ordinary
 * property storage, no hooks, coercion, unmodelled reference cells or hidden effects.
 * Read proof separately certifies accessible ordinary initialized storage,
 * canonical owner and no hooks, reference creation or hidden effects.
 * Reference proof separately certifies initialized, accessible, untyped,
 * ordinary writable storage without hooks or unmodelled aliases, including
 * safe future indirect writes and no destructor/callback effects.
 * All proofs must return the same canonical owner for the same slot.
 * Proofs must be deterministic and stable under loss of precision.
 * Thread-safety: depends on supplied callbacks.
 * Side effects: callbacks only; no autoload or source execution here.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\NewNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
 *
 * $node = (new PhpParser())->parse('<?php new Order();')->ast?->children()[0]->children()[0];
 * assert($node instanceof NewNode);
 *
 * $strict  = new HeapTransferPolicy();   // without a proof, no allocation is certified
 * $trusted = new HeapTransferPolicy(allocationProof: static fn (NewNode $new): string => 'order');
 *
 * assert($strict->allocationClass($node) === null);
 * assert($trusted->allocationClass($node) === 'order');
 * ```
 *
 * References: conservative effect summaries and strong-update preconditions.
 *
 * @experimental
 */
final readonly class HeapTransferPolicy
{
    /**
     * @param (\Closure(NewNode): ?string)|null $allocationProof
     * @param (\Closure(PropertyAccessNode, AbstractType, AbstractType): ?string)|null $propertyProof
     * @param (\Closure(PropertyAccessNode, AbstractType): ?string)|null $readProof
     * @param (\Closure(PropertyAccessNode, AbstractType): ?string)|null $referenceProof
     * @param (\Closure(FunctionCallNode): bool)|null $arrayKeyExistsProof
     * @param (\Closure(ArrayLiteralNode): bool)|null $literalOrderProof
     * @param (\Closure(FunctionCallNode): ?FunctionEffectSummary)|null $functionSummaryProof
     */
    public function __construct(
        private ?\Closure $allocationProof = null,
        private ?\Closure $propertyProof = null,
        private ?\Closure $readProof = null,
        private ?\Closure $referenceProof = null,
        private ?\Closure $arrayKeyExistsProof = null,
        private ?\Closure $literalOrderProof = null,
        private ?DeclaredPropertyResolver $declaredProperties = null,
        private ?\Closure $functionSummaryProof = null,
        private ?InferredFunctionIndex $inferredFunctions = null,
        private ?InferredMethodEffects $inferredMethods = null,
        private PredicateRefiner $predicates = new PredicateRefiner(),
        private ?ReceiverConstructorEffects $constructors = null,
    ) {}

    /**
     * Certify that the selected runtime evaluates literal items in source
     * order, including nested literals, before the enclosing assignment.
     * Not a consequence of operator precedence or generic PHP semantics.
     */
    public function orderedLiteralEffects(ArrayLiteralNode $node): bool
    {
        $proof = $this->literalOrderProof;

        return $proof !== null && $proof($node);
    }

    /** Certify that a direct call resolves to the native global function. */
    public function nativeArrayKeyExists(FunctionCallNode $node): bool
    {
        $callee = $node->callee();

        if (!$callee instanceof NameNode || $callee->attribute('parenthesized') === true) {
            return false;
        }

        if (strtolower($callee->name()) === '\array_key_exists') {
            return true;
        }

        $proof = $this->arrayKeyExistsProof;

        return $proof !== null && $proof($node);
    }

    /**
     * Certify resolved function identity, signature and complete effects,
     * including argument binding, termination, coercion and hidden callbacks.
     */
    public function functionSummary(FunctionCallNode $node): ?FunctionEffectSummary
    {
        $callee = $node->callee();

        if (!$callee instanceof NameNode || $callee->attribute('parenthesized') === true) {
            return null;
        }

        if ($this->inferredFunctions !== null) {
            return $this->inferredFunctions->resolve($node);
        }

        $proof = $this->functionSummaryProof;

        return $proof === null ? null : $proof($node);
    }

    /** @param list<AbstractType> $types */
    public function specializedFunctionSummary(FunctionCallNode $node, array $types): ?FunctionEffectSummary
    {
        return $this->inferredFunctions === null ? $this->functionSummary($node)
            : $this->inferredFunctions->resolveSpecialized($node, $types);
    }

    /** @return non-empty-list<FunctionEffectSummary>|null */
    public function methodSummaries(MethodCallNode|StaticCallNode $node, HeapFlowState $input): ?array
    {
        return $this->inferredMethods?->resolve($node, $input);
    }

    public function receiverEffects(MethodCallNode $node, HeapFlowState $input): ?FunctionCallResult
    {
        return $this->inferredMethods?->receiverEffects($node, $input);
    }

    public function predicateRefiner(): PredicateRefiner
    {
        return $this->inferredFunctions === null ? $this->predicates : $this->predicates->withFunctions($this->inferredFunctions);
    }

    public function construct(NewNode $node, HeapFlowState $input, string $target, HeapRegion $region): ?HeapFlowState
    {
        return $this->constructors?->allocate(node: $node, input: $input, target: $target, region: $region);
    }

    public function allocationClass(NewNode $node): ?string
    {
        $proof = $this->allocationProof;

        return $proof === null ? null : $proof($node);
    }

    public function usesDeclaredProperties(): bool
    {
        return $this->declaredProperties !== null;
    }

    public function readOwner(PropertyAccessNode $node, AbstractType $receiver): ?string
    {
        if ($this->declaredProperties !== null) {
            return $this->declaredProperties->resolve($node, $receiver)?->owner;
        }

        $proof = $this->readProof;

        return $proof === null ? null : $proof($node, $receiver);
    }

    public function referenceOwner(PropertyAccessNode $node, AbstractType $receiver): ?string
    {
        if ($this->declaredProperties !== null) {
            $property = $this->declaredProperties->resolve($node, $receiver);

            return $property !== null && $property->allowsReference() ? $property->owner : null;
        }

        $proof = $this->referenceProof;

        return $proof === null ? null : $proof($node, $receiver);
    }

    public function propertyOwner(PropertyAccessNode $node, AbstractType $receiver, AbstractType $value): ?string
    {
        if ($this->declaredProperties !== null) {
            $property = $this->declaredProperties->resolve($node, $receiver);

            return $property !== null && $property->allowsWrite($value) ? $property->owner : null;
        }

        $proof = $this->propertyProof;

        return $proof === null ? null : $proof(...[$node, $receiver, $value]);
    }
}
