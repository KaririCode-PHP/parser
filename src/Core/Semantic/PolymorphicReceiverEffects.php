<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\MethodCallNode;

/**
 * Interprets exhaustive receiver alternatives independently.
 *
 * Preconditions: known finite receiver classes and allocation regions, independent
 * receiver local, no hidden effects. The Cartesian product conservatively
 * overapproximates class/region correlation; unproved alternatives reject all.
 * Thread-safety: immutable configuration.
 * Side effects: none.
 * Example: two possible receivers with different setter implementations.
 * References: disjunctive abstract interpretation.
 *
 * @experimental
 */
final readonly class PolymorphicReceiverEffects
{
    private const int MAX_ALTERNATIVES = 32;

    public function __construct(private NominalTypeIndex $index) {}

    /** @param non-empty-list<ResolvedMethod> $targets */
    public function evaluate(MethodCallNode $call, array $targets, HeapFlowState $input): ?FunctionCallResult
    {
        $engine = new ReceiverMethodEffects($this->index);

        if (count($targets) === 1) {
            $result = $engine->evaluate(call: $call, target: $targets[0], input: $input);

            if ($result !== null) {
                return $result;
            }
        }

        $receiver = PhpExpressionTypes::localName($call->object());

        if ($receiver === null) {
            return null;
        }

        $points = $input->points->pointsTo($receiver);
        $regions = $points->regions();

        if ($points->isUnknown || $points->mayBeNonHeap || $regions === [] || count($regions) * count($targets) > self::MAX_ALTERNATIVES) {
            return null;
        }

        return $this->alternatives(call: $call, targets: $targets, regions: $regions, input: $input);
    }

    /**
     * @param non-empty-list<ResolvedMethod> $targets
     * @param non-empty-list<HeapRegion> $regions
     */
    private function alternatives(MethodCallNode $call, array $targets, array $regions, HeapFlowState $input): ?FunctionCallResult
    {
        /** @var FunctionCallResult|null $result Psalm loses the type of a loop's accumulator that starts as null (E-077). */
        $result = null;

        foreach ($targets as $target) {
            $alternative = $this->target(call: $call, target: $target, regions: $regions, input: $input);

            if ($alternative === null) {
                return null;
            }

            $result = $result === null ? $alternative : $result->join($alternative);

            if ($result === null) {
                return null;
            }
        }

        return $result;
    }

    /** @param non-empty-list<HeapRegion> $regions */
    private function target(MethodCallNode $call, ResolvedMethod $target, array $regions, HeapFlowState $input): ?FunctionCallResult
    {
        $receiver = PhpExpressionTypes::localName($call->object());

        if ($receiver === null || $target->calledClass === null) {
            return null;
        }

        /** @var FunctionCallResult|null $result Psalm loses the type of a loop's accumulator that starts as null (E-077). */
        $result = null;
        $engine = new ReceiverMethodEffects($this->index);

        foreach ($regions as $region) {
            $state = $input->receiverAlternative(name: $receiver, type: AbstractType::exactObject($target->calledClass), region: $region);
            $alternative = $state === null ? null : $engine->evaluate(call: $call, target: $target, input: $state);

            if ($alternative === null) {
                return null;
            }

            $result = $result === null ? $alternative : $result->join($alternative);

            if ($result === null) {
                return null;
            }
        }

        return $result;
    }
}
