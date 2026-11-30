<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

/**
 * Product of local types, points-to, heap facts and possible escapes.
 *
 * Preconditions: independent local slots; all operations must be modelled.
 * Thread-safety: immutable.
 * Side effects: none; unsupported effects invalidate every component.
 * Example: HeapFlowState::empty().
 * References: reduced product domains and forward abstract interpretation.
 */
final readonly class HeapFlowState
{
    private function __construct(
        public TypeEnvironment $types,
        public PointsToState $points,
        public AbstractHeap $heap,
        public EscapeState $escapes,
        public ArrayValueState $arrays,
    ) {}

    public static function empty(): self
    {
        return new self(
            types: TypeEnvironment::empty(),
            points: PointsToState::empty(),
            heap: AbstractHeap::empty(),
            escapes: EscapeState::empty(),
            arrays: ArrayValueState::empty(),
        );
    }

    public function isInvalidated(): bool
    {
        return $this->types->hasUnknownAliases || $this->points->isSaturated
            || $this->heap->isSaturated || $this->escapes->isSaturated || $this->arrays->isSaturated;
    }

    public function invalidate(): self
    {
        return new self(
            types: $this->types->invalidateAliases(),
            points: $this->points->invalidate(),
            heap: $this->heap->invalidate(),
            escapes: $this->escapes->invalidate(),
            arrays: $this->arrays->invalidate(),
        );
    }

    public function assign(string $name, AbstractType $type, PointsToSet $value, ?ArraySnapshot $array = null): self
    {
        if ($this->isInvalidated()) {
            return $this->invalidate();
        }

        return (new self(
            types: $this->types->assign($name, $type),
            points: $this->points->assign($name, $value),
            heap: $this->heap,
            escapes: $this->escapes,
            arrays: $this->arrays->assign($name, $array),
        ))->normalize();
    }

    public function allocate(string $name, AbstractType $type, HeapRegion $region): self
    {
        if ($this->isInvalidated()) {
            return $this->invalidate();
        }

        return (new self(
            types: $this->types->assign($name, $type),
            points: $this->points->allocate($name, $region),
            heap: $this->heap->forgetRegion($region),
            escapes: $this->escapes,
            arrays: $this->arrays->assign($name, null),
        ))->normalize();
    }

    public function withTypes(TypeEnvironment $types): self
    {
        return (new self(
            types: $types,
            points: $this->points,
            heap: $this->heap,
            escapes: $this->escapes,
            arrays: $this->arrays,
        ))->normalize();
    }

    /**
     * The caller certifies that the resolved field access has no hidden effects.
     * Strong writes additionally require a singleton, unescaped receiver.
     */
    public function writeProperty(string $receiver, MemoryLocation $location, AbstractType $type, PointsToSet $value): self
    {
        if ($this->isInvalidated() || $this->escapes->mayEscape($location->region)) {
            return $this->invalidate();
        }

        $owner = $this->points->pointsTo($receiver)->singletonRegion();

        if ($owner === null || !$owner->equivalent($location->region)) {
            return $this->invalidate();
        }

        $singleton = $this->points->uniqueObjectRegion($receiver) !== null;

        return (new self(
            types: $this->types,
            points: $this->points,
            heap: $this->heap->write(location: $location, type: $type, singleton: $singleton, points: $value),
            escapes: $this->escapes->link(PointsToSet::region($owner), $value),
            arrays: $this->arrays,
        ))->normalize();
    }

    public function expose(PointsToSet $value): self
    {
        $escapes = $this->escapes->expose($value);

        return (new self(
            types: $this->types,
            points: $this->points,
            heap: $escapes->invalidateEscapedHeap($this->heap),
            escapes: $escapes,
            arrays: $this->arrays,
        ))->normalize();
    }

    public function join(self $other): self
    {
        return (new self(
            types: $this->types->join($other->types),
            points: $this->points->join($other->points),
            heap: $this->heap->join($other->heap),
            escapes: $this->escapes->join($other->escapes),
            arrays: $this->arrays->join($other->arrays),
        ))->normalize();
    }

    public function equivalent(self $other): bool
    {
        return $this->types->equivalent($other->types)
            && $this->points->equivalent($other->points)
            && $this->heap->equivalent($other->heap)
            && $this->escapes->equivalent($other->escapes)
            && $this->arrays->equivalent($other->arrays);
    }

    private function normalize(): self
    {
        if ($this->isInvalidated()) {
            return $this->invalidate();
        }

        return new self(
            types: $this->types,
            points: $this->points,
            heap: $this->escapes->invalidateEscapedHeap($this->heap),
            escapes: $this->escapes,
            arrays: $this->arrays,
        );
    }
}
