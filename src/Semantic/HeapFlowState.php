<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\AllocationMultiplicity;
use KaririCode\Parser\Enum\HeapRegionKind;

/**
 * Product of local types, points-to, heap facts and possible escapes.
 *
 * Preconditions: initially independent local slots; all reference events and
 * operations must be modelled. Only certified singleton object fields can
 * become reference slots; array element reference cells are unsupported.
 * Thread-safety: immutable.
 * Side effects: none; unsupported effects invalidate every component.
 * Example: HeapFlowState::empty().
 * References: reduced product domains and forward abstract interpretation.
 */
final readonly class HeapFlowState
{
    private const int MAX_REFERENCE_PROPERTIES = 128;

    /** @param array<string, MemoryLocation> $referenceProperties */
    private function __construct(
        public TypeEnvironment $types,
        public PointsToState $points,
        public AbstractHeap $heap,
        public EscapeState $escapes,
        public ArrayValueState $arrays,
        private array $referenceProperties = [],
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

        $aliases = $this->types->aliasRelations();

        return (new self(
            types: $this->types->assign($name, $type),
            points: $this->points->assign(variable: $name, value: $value, aliases: $aliases),
            heap: $this->heap,
            escapes: $this->escapes,
            arrays: $this->arrays->assignAliased(name: $name, value: $array, aliases: $aliases),
            referenceProperties: $this->referenceProperties,
        ))->normalize();
    }

    public function allocate(string $name, AbstractType $type, HeapRegion $region): self
    {
        if ($this->isInvalidated()) {
            return $this->invalidate();
        }

        $aliases = $this->types->aliasRelations();

        return (new self(
            types: $this->types->assign($name, $type),
            points: $this->points->allocate(variable: $name, region: $region, aliases: $aliases),
            heap: $this->heap->forgetRegion($region),
            escapes: $this->escapes,
            arrays: $this->arrays->assignAliased(name: $name, value: null, aliases: $aliases),
            referenceProperties: $this->referenceProperties,
        ))->normalize();
    }

    /** Registers a certified, initialized singleton property as a logical slot. */
    public function registerReferenceProperty(MemoryLocation $location): self
    {
        $name = ReferenceSlot::heapStorageName($location);

        if (isset($this->referenceProperties[$name])) {
            return $this;
        }

        if (!$this->eligibleReferenceRegion($location) || count($this->referenceProperties) >= self::MAX_REFERENCE_PROPERTIES) {
            return $this->invalidate();
        }

        $properties = $this->referenceProperties;
        $properties[$name] = $location;

        return (new self(
            types: $this->types->assign($name, $this->heap->read($location)),
            points: $this->points->assign($name, $this->heap->readPoints($location)),
            heap: $this->heap,
            escapes: $this->escapes,
            arrays: $this->arrays,
            referenceProperties: $properties,
        ))->normalize();
    }

    private function eligibleReferenceRegion(MemoryLocation $location): bool
    {
        return $location->region->kind === HeapRegionKind::Object_
            && $this->points->multiplicity($location->region) === AllocationMultiplicity::AtMostOne
            && !$this->escapes->mayEscape($location->region);
    }

    /** Rebinding changes the target slot only, not its former aliases. */
    public function bindReference(string $target, string $source): self
    {
        if ($this->isInvalidated()) {
            return $this->invalidate();
        }

        return (new self(
            types: $this->types->bindReference($target, $source),
            points: $this->points->assign($target, $this->points->pointsTo($source)),
            heap: $this->heap,
            escapes: $this->escapes,
            arrays: $this->arrays->assign($target, $this->arrays->valueOf($source)),
            referenceProperties: $this->referenceProperties,
        ))->normalize();
    }

    /** Detach one local without writing the remaining reference group. */
    public function detachReference(string $name): self
    {
        if ($this->isInvalidated()) {
            return $this->invalidate();
        }

        return (new self(
            types: $this->types->detachReference($name),
            points: $this->points->assign($name, PointsToSet::unknown()),
            heap: $this->heap,
            escapes: $this->escapes,
            arrays: $this->arrays->assign($name, null),
            referenceProperties: $this->referenceProperties,
        ))->normalize();
    }

    /** Type narrowing must preserve the existing local alias relations. */
    public function withTypes(TypeEnvironment $types): self
    {
        return (new self(
            types: $types,
            points: $this->points,
            heap: $this->heap,
            escapes: $this->escapes,
            arrays: $this->arrays,
            referenceProperties: $this->referenceProperties,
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

        $name = ReferenceSlot::heapStorageName($location);

        if (isset($this->referenceProperties[$name])) {
            return $this->assign(name: $name, type: $type, value: $value);
        }

        $singleton = $this->points->uniqueObjectRegion($receiver) !== null;

        return (new self(
            types: $this->types,
            points: $this->points,
            heap: $this->heap->write(location: $location, type: $type, singleton: $singleton, points: $value),
            escapes: $this->escapes->link(PointsToSet::region($owner), $value),
            arrays: $this->arrays,
            referenceProperties: $this->referenceProperties,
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
            referenceProperties: $this->referenceProperties,
        ))->normalize();
    }

    public function join(self $other): self
    {
        if (!$this->sameReferenceProperties($other)) {
            return $this->invalidate();
        }

        return (new self(
            types: $this->types->join($other->types),
            points: $this->points->join($other->points),
            heap: $this->heap->join($other->heap),
            escapes: $this->escapes->join($other->escapes),
            arrays: $this->arrays->join($other->arrays),
            referenceProperties: $this->referenceProperties,
        ))->normalize();
    }

    public function equivalent(self $other): bool
    {
        return $this->types->equivalent($other->types)
            && $this->points->equivalent($other->points)
            && $this->heap->equivalent($other->heap)
            && $this->escapes->equivalent($other->escapes)
            && $this->arrays->equivalent($other->arrays)
            && $this->sameReferenceProperties($other);
    }

    private function sameReferenceProperties(self $other): bool
    {
        return count($this->referenceProperties) === count($other->referenceProperties)
            && array_diff_key($this->referenceProperties, $other->referenceProperties) === [];
    }

    private function synchronizeReferenceProperties(): self
    {
        $state = $this;

        foreach ($this->referenceProperties as $name => $location) {
            $state = $state->synchronizeProperty($name, $location);

            if ($state->isInvalidated()) {
                return $state->invalidate();
            }
        }

        return $state;
    }

    private function synchronizeProperty(string $name, MemoryLocation $location): self
    {
        $type = $this->types->typeOf($name);
        $points = $this->points->pointsTo($name);

        if (!$this->eligibleReferenceRegion($location) || $type->contains(Kind::Array_) || $points->isUnknown) {
            return $this->invalidate();
        }

        return new self(
            types: $this->types,
            points: $this->points,
            heap: $this->heap->write(location: $location, type: $type, singleton: true, points: $points),
            escapes: $this->escapes->link(PointsToSet::region($location->region), $points),
            arrays: $this->arrays,
            referenceProperties: $this->referenceProperties,
        );
    }

    private function normalize(): self
    {
        if ($this->isInvalidated()) {
            return $this->invalidate();
        }

        $state = $this->synchronizeReferenceProperties();

        if ($state->isInvalidated()) {
            return $state->invalidate();
        }

        return new self(
            types: $state->types,
            points: $state->points,
            heap: $state->escapes->invalidateEscapedHeap($state->heap),
            escapes: $state->escapes,
            arrays: $state->arrays,
            referenceProperties: $state->referenceProperties,
        );
    }
}
