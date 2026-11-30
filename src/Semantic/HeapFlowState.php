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
 * operations must be modelled. Certified object fields and initialized flat
 * array elements can become logical reference slots.
 * Thread-safety: immutable.
 * Side effects: none; unsupported effects invalidate every component.
 * Example: HeapFlowState::empty().
 * References: reduced product domains and forward abstract interpretation.
 */
final readonly class HeapFlowState
{
    private const int MAX_REFERENCE_PROPERTIES = 128;
    private const int MAX_REFERENCE_ELEMENTS = 128;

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
        if ($this->isInvalidated() || ($array?->hasReferences() ?? false)) {
            return $this->invalidate();
        }

        if ($this->hasElementReferences($name)) {
            return $this->releaseArrayReferences($name)->assign(name: $name, type: $type, value: $value, array: $array);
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

        if ($this->hasElementReferences($name)) {
            return $this->releaseArrayReferences($name)->allocate(name: $name, type: $type, region: $region);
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

    private function hasElementReferences(string $name): bool
    {
        return $this->arrays->valueOf($name)?->hasReferences() ?? false;
    }

    private function independentArray(string $name): bool
    {
        return $this->types->typeOf($name)->equivalent(AbstractType::of(Kind::Array_))
            && count($this->types->aliasRelations()->affectedByWrite($name)) === 1;
    }

    private function withArrayFacts(TypeEnvironment $types, PointsToState $points, ArrayValueState $arrays): self
    {
        return (new self(
            types: $types,
            points: $points,
            heap: $this->heap,
            escapes: $this->escapes,
            arrays: $arrays,
            referenceProperties: $this->referenceProperties,
        ))->normalize();
    }

    /** An alias change can affect deferred separation even via a different owner. */
    private function touchesPendingReference(string $slot): bool
    {
        $aliases = $this->types->aliasRelations();
        $affected = array_fill_keys($aliases->affectedByWrite($slot), true);

        foreach (array_keys($this->arrays->referenceLayouts()) as $owner) {
            if (array_intersect_key($affected, array_flip($this->arrays->pendingReferenceSlots($owner))) !== []) {
                return true;
            }
        }

        return false;
    }

    /** Discard only independent logical element slots, retaining other aliases. */
    private function releaseArrayReferences(string $name): self
    {
        $snapshot = $this->arrays->valueOf($name);

        if ($snapshot === null || !$this->independentArray($name) || $this->arrays->hasPendingBacking($name)) {
            return $this->invalidate();
        }

        return $this->retireArraySlots(
            name: $name,
            updated: null,
            slots: array_values($snapshot->referenceLayout()),
        );
    }

    /** @param list<string> $slots */
    private function retireArraySlots(string $name, ?ArraySnapshot $updated, array $slots): self
    {
        $types = $this->types;
        $points = $this->points;

        foreach ($slots as $slot) {
            if ($this->touchesPendingReference($slot)) {
                return $this->invalidate();
            }

            $types = $types->detachReference($slot);
            $points = $points->assign($slot, PointsToSet::unknown());
        }

        return $this->withArrayFacts(types: $types, points: $points, arrays: $this->arrays->assign($name, $updated));
    }

    /** Register only an initialized exact offset of an independent local array. */
    public function registerReferenceElement(string $name, int|string $key): self
    {
        $snapshot = $this->arrays->valueOf($name);
        $cell = $snapshot?->read($key);

        if ($this->isInvalidated() || $snapshot === null || $cell === null || !$this->independentArray($name)
            || $this->arrays->hasPendingBacking($name)) {
            return $this->invalidate();
        }

        if ($snapshot->hasNestedValues()) {
            return $this->invalidate();
        }

        if ($snapshot->referenceSlot($key) !== null) {
            return $this;
        }

        $slot = ReferenceSlot::arrayStorageName($name, $key);

        return $this->withArrayFacts(
            types: $this->types->assign($slot, $cell->type),
            points: $this->points->assign($slot, $cell->points),
            arrays: $this->arrays->assign($name, $snapshot->withReferenceSlot($key, $slot)),
        );
    }

    /** @param non-empty-list<int|string> $path */
    public function registerReferencePath(string $name, array $path): self
    {
        if (count($path) === 1) {
            return $this->registerReferenceElement($name, $path[0]);
        }

        $snapshot = $this->arrays->valueOf($name);
        $cell = $snapshot?->readPath($path);

        if ($this->isInvalidated() || $snapshot === null || $cell === null || !$this->independentArray($name)
            || $this->arrays->hasPendingBacking($name)) {
            return $this->invalidate();
        }

        $slot = ReferenceSlot::arrayPathStorageName($name, $path);

        if ($snapshot->hasNestedSlot($slot)) {
            return $this;
        }

        return $this->registerNestedSlot(name: $name, path: $path, slot: $slot, cell: $cell);
    }

    /** @param non-empty-list<int|string> $path */
    private function registerNestedSlot(string $name, array $path, string $slot, HeapCell $cell): self
    {
        $snapshot = $this->arrays->valueOf($name)?->withNestedReference($path, $slot);

        if ($snapshot === null || $cell->points->isUnknown) {
            return $this->invalidate();
        }

        return $this->withArrayFacts(
            types: $this->types->assign($slot, $cell->type),
            points: $this->points->assign($slot, $cell->points),
            arrays: $this->arrays->assign($name, $snapshot),
        );
    }

    /** @param non-empty-list<int|string> $path */
    public function writeReferencePath(string $name, array $path, HeapCell $cell): self
    {
        $snapshot = $this->arrays->valueOf($name);

        if ($this->isInvalidated() || $snapshot === null || !$snapshot->hasNestedReferences()
            || !$this->independentArray($name)) {
            return $this->invalidate();
        }

        $slot = ReferenceSlot::arrayPathStorageName($name, $path);

        if ($snapshot->hasNestedSlot($slot)) {
            return $this->withArrayFacts(
                types: $this->types,
                points: $this->points,
                arrays: $this->arrays->separateNestedPath($name, $path),
            )->assign(name: $slot, type: $cell->type, value: $cell->points);
        }

        if ($this->arrays->hasPendingBacking($name)) {
            return $this->writePendingNestedPath(name: $name, snapshot: $snapshot, path: $path, cell: $cell);
        }

        return $this->applyArrayLifecycle(
            name: $name,
            previous: $snapshot,
            updated: $snapshot->replacePath($path, $cell),
        );
    }

    /** @param non-empty-list<int|string> $path */
    private function writePendingNestedPath(string $name, ArraySnapshot $snapshot, array $path, HeapCell $cell): self
    {
        $updated = $snapshot->writeTrackedPath($path, $cell);

        return $updated === null ? $this->invalidate() : $this->withArrayFacts(
            types: $this->types,
            points: $this->points,
            arrays: $this->arrays->separateNestedPath($name, $path)->assign($name, $updated),
        );
    }

    /** Retire only slots absent from the new snapshot, without writing their values. */
    private function applyArrayLifecycle(string $name, ArraySnapshot $previous, ?ArraySnapshot $updated): self
    {
        if ($updated === null) {
            return $this->invalidate();
        }

        $removed = array_diff_key($previous->referenceLayout(), $updated->referenceLayout());

        return $this->retireArraySlots(name: $name, updated: $updated, slots: array_values($removed));
    }

    /** @param non-empty-list<int|string> $path */
    public function detachArrayPath(string $name, array $path): self
    {
        $snapshot = $this->arrays->valueOf($name);

        if ($this->isInvalidated() || $snapshot === null || !$this->independentArray($name)
            || $this->arrays->hasPendingBacking($name)) {
            return $this->invalidate();
        }

        if (count($path) === 1 && !$snapshot->hasNestedReferences()) {
            return $this->detachArrayElement($name, $path[0]);
        }

        return $this->applyArrayLifecycle(name: $name, previous: $snapshot, updated: $snapshot->withoutPath($path));
    }

    /** A value write through an exact offset, not replacement of the array slot. */
    public function writeArrayElement(string $name, int|string $key, HeapCell $cell): self
    {
        $snapshot = $this->arrays->valueOf($name);

        if ($this->isInvalidated() || $snapshot === null) {
            return $this->invalidate();
        }

        if ($snapshot->hasNestedReferences()) {
            return $this->writeReferencePath(name: $name, path: [$key], cell: $cell);
        }

        $slot = $snapshot->referenceSlot($key);

        if ($slot !== null) {
            return $this->withArrayFacts(
                types: $this->types,
                points: $this->points,
                arrays: $this->arrays->separate($name),
            )->assign(name: $slot, type: $cell->type, value: $cell->points);
        }

        $updated = $snapshot->write($key, $cell);

        if ($updated === null) {
            return $this->invalidate();
        }

        return $updated->referenceSlots() === []
            ? $this->assign(name: $name, type: AbstractType::of(Kind::Array_), value: PointsToSet::unknown(), array: $updated)
            : $this->withArrayFacts(types: $this->types, points: $this->points, arrays: $this->arrays->separate($name)->assign($name, $updated));
    }

    /** Detach an exact logical element when its reference group is safe. */
    public function detachArrayElement(string $name, int|string $key): self
    {
        $snapshot = $this->arrays->valueOf($name);

        if ($this->isInvalidated() || $snapshot === null || $snapshot->hasNestedReferences()
            || !$this->independentArray($name) || $this->arrays->hasPendingBacking($name)) {
            return $this->invalidate();
        }

        $slot = $snapshot->referenceSlot($key);

        if ($slot !== null && $this->touchesPendingReference($slot)) {
            return $this->invalidate();
        }

        $arrays = $this->arrays->assign($name, $snapshot->withoutElement($key));

        return $slot === null
            ? $this->withArrayFacts(types: $this->types, points: $this->points, arrays: $arrays)
            : $this->withArrayFacts(
                types: $this->types->detachReference($slot),
                points: $this->points->assign($slot, PointsToSet::unknown()),
                arrays: $arrays,
            );
    }

    /** Copy flat values independently; preserve only definitely live shared references. */
    public function copyReferenceArray(string $target, string $source): self
    {
        $snapshot = $this->arrays->valueOf($source);

        if ($this->isInvalidated() || $snapshot === null || !$this->independentArray($source)) {
            return $this->invalidate();
        }

        if ($target === $source) {
            return $this;
        }

        if ($this->hasElementReferences($target) || count($this->types->aliasRelations()->affectedByWrite($target)) !== 1) {
            return $this->invalidate();
        }

        $prepared = $snapshot->hasNestedReferences()
            ? $this->prepareNestedReferenceCopy($target, $snapshot)
            : $this->prepareReferenceCopy($target, $snapshot);

        if ($prepared === null) {
            return $this->invalidate();
        }

        [$types, $points, $copy] = $prepared;
        $arrays = $this->arrays->assign($target, $copy);

        $arrays = $this->trackReferenceCopy(
            arrays: $arrays,
            copy: $copy,
            target: $target,
            source: $source,
        );

        return $this->withArrayFacts(types: $types, points: $points, arrays: $arrays);
    }

    private function trackReferenceCopy(ArrayValueState $arrays, ArraySnapshot $copy, string $target, string $source): ArrayValueState
    {
        if ($copy->hasNestedReferences()) {
            return $arrays->markNestedCopy(target: $target, source: $source, paths: $copy->nestedReferencePaths());
        }

        return $copy->hasReferences() ? $arrays->markSharedCopy($target, $source) : $arrays;
    }

    /**
     * Only definitely live reference groups can be duplicated in a nested tree.
     * Each reference-bearing parent path has independent backing relations.
     * @return array{TypeEnvironment, PointsToState, ArraySnapshot}|null
     */
    private function prepareNestedReferenceCopy(string $target, ArraySnapshot $snapshot): ?array
    {
        $copy = $snapshot->withoutReferences();
        $types = $this->types->assign($target, AbstractType::of(Kind::Array_));
        $points = $this->points->assign($target, PointsToSet::unknown());
        $aliases = $this->types->aliasRelations();

        foreach ($snapshot->nestedReferencePaths() as $slot => $path) {
            $definite = count($aliases->definiteWriteTargets($slot));

            if ($definite <= 1 || $definite !== count($aliases->affectedByWrite($slot))) {
                return null;
            }

            $newSlot = ReferenceSlot::arrayPathStorageName($target, $path);
            $copy = $copy->withNestedReference($path, $newSlot);

            if ($copy === null) {
                return null;
            }

            $types = $types->bindReference($newSlot, $slot);
            $points = $points->assign($newSlot, $points->pointsTo($slot));
        }

        return [$types, $points, $copy];
    }

    /** @return array{TypeEnvironment, PointsToState, ArraySnapshot}|null */
    private function prepareReferenceCopy(string $target, ArraySnapshot $snapshot): ?array
    {
        $copy = $snapshot->withoutReferences();
        $types = $this->types->assign($target, AbstractType::of(Kind::Array_));
        $points = $this->points->assign($target, PointsToSet::unknown());
        $aliases = $this->types->aliasRelations();

        foreach ($snapshot->referenceSlots() as $key => $slot) {
            $definite = count($aliases->definiteWriteTargets($slot));

            if ($definite !== count($aliases->affectedByWrite($slot))) {
                return null;
            }

            if ($definite > 1) {
                $newSlot = ReferenceSlot::arrayStorageName($target, $key);
                $types = $types->bindReference($newSlot, $slot);
                $points = $points->assign($newSlot, $points->pointsTo($slot));
                $copy = $copy->withReferenceSlot($key, $newSlot);
            }
        }

        return [$types, $points, $copy];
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
        if ($this->isInvalidated() || $this->touchesPendingReference($target) || $this->touchesPendingReference($source)
            || $this->hasElementReferences($target) || $this->hasElementReferences($source)) {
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
        if ($this->isInvalidated() || $this->touchesPendingReference($name)) {
            return $this->invalidate();
        }

        if ($this->hasElementReferences($name)) {
            return $this->releaseArrayReferences($name)->detachReference($name);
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
        $layouts = $this->arrays->referenceLayouts();
        $arrays = $this->arrays->join($other->arrays);

        if (!$this->sameReferenceProperties($other) || $layouts !== $other->arrays->referenceLayouts()
            || $layouts !== $arrays->referenceLayouts()) {
            return $this->invalidate();
        }

        return (new self(
            types: $this->types->join($other->types),
            points: $this->points->join($other->points),
            heap: $this->heap->join($other->heap),
            escapes: $this->escapes->join($other->escapes),
            arrays: $arrays,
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

    /** Refresh array snapshots from the same alias/type/points-to facts as properties. */
    private function synchronizeReferenceArrays(): self
    {
        $arrays = $this->arrays;
        $count = 0;

        foreach ($arrays->referenceLayouts() as $name => $slots) {
            $snapshot = $arrays->valueOf($name);
            $count += count($slots);

            if ($snapshot === null || !$this->independentArray($name) || $count > self::MAX_REFERENCE_ELEMENTS) {
                return $this->invalidate();
            }

            foreach ($slots as $key => $slot) {
                $type = $this->types->typeOf($slot);
                $points = $this->points->pointsTo($slot);

                if ($type->contains(Kind::Array_) || $points->isUnknown) {
                    return $this->invalidate();
                }

                $snapshot = $snapshot->writeReferenceFact($key, new HeapCell($type, $points));

                if ($snapshot === null) {
                    return $this->invalidate();
                }
            }

            $arrays = $arrays->assign($name, $snapshot);
        }

        return new self(
            types: $this->types,
            points: $this->points,
            heap: $this->heap,
            escapes: $this->escapes,
            arrays: $arrays,
            referenceProperties: $this->referenceProperties,
        );
    }

    private function normalize(): self
    {
        if ($this->isInvalidated()) {
            return $this->invalidate();
        }

        $state = $this->synchronizeReferenceProperties()->synchronizeReferenceArrays();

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
