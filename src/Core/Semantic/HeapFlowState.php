<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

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
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $state = HeapFlowState::empty()->allocate(
 *     name: '$order',
 *     type: AbstractType::exactObject('App\Order'),
 *     region: new HeapRegion(HeapRegionKind::Object_, 'checkout.php:12'),
 * );
 *
 * assert($state->types->typeOf('$order')->exactClass() === 'app\order');
 * assert($state->points->uniqueObjectRegion('$order')?->site === 'checkout.php:12');
 * assert($state->invalidate()->isInvalidated());
 * ```
 *
 * References: reduced product domains and forward abstract interpretation.
 *
 * @experimental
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

    /** @param non-empty-list<int|string>|null $keys */
    public function assignCell(string $name, HeapCell $cell, ?array $keys): self
    {
        $state = $this->assign(name: $name, type: $cell->type, value: $cell->points, array: $cell->array);

        if ($keys === null || $state->isInvalidated() || count($state->types->aliasRelations()->affectedByWrite($name)) !== 1) {
            return $state;
        }

        return $state->withTypes($state->types->assign(variable: $name, type: $cell->type, keys: $keys));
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

    /**
     * @param list<string> $slots
     * @param non-empty-list<int|string>|null $writtenPath
     */
    private function retireArraySlots(string $name, ?ArraySnapshot $updated, array $slots, ?array $writtenPath = null): self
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

        $arrays = $this->arrays;

        if ($writtenPath !== null) {
            $arrays = $arrays->separateNestedPath($name, $writtenPath);
        }

        return $this->withArrayFacts(types: $types, points: $points, arrays: $arrays->assign($name, $updated));
    }

    /** Register only an initialized exact offset of an independent local array. */
    public function registerReferenceElement(string $name, int|string $key): self
    {
        return $this->registerReferencePath($name, [$key]);
    }

    /** @param non-empty-list<int|string> $path */
    public function registerReferencePath(string $name, array $path): self
    {
        $snapshot = $this->arrays->valueOf($name);
        $cell = $snapshot?->readPath($path);

        if ($this->isInvalidated() || $snapshot === null || $cell === null || !$this->independentArray($name)
            || $this->arrays->hasPendingPath($name, $path)) {
            return $this->invalidate();
        }

        $slot = ReferenceSlot::arrayPathStorageName($name, $path);

        if ($snapshot->hasReferenceSlot($slot)) {
            return $this;
        }

        return $this->registerArraySlot(name: $name, path: $path, slot: $slot, cell: $cell);
    }

    /** @param non-empty-list<int|string> $path */
    private function registerArraySlot(string $name, array $path, string $slot, HeapCell $cell): self
    {
        $snapshot = $this->arrays->valueOf($name)?->withPathReference($path, $slot);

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

        if ($this->isInvalidated() || $snapshot === null || !$snapshot->hasReferences()
            || !$this->independentArray($name)) {
            return $this->invalidate();
        }

        $slot = ReferenceSlot::arrayPathStorageName($name, $path);

        if ($snapshot->hasReferenceSlot($slot)) {
            return $this->withArrayFacts(
                types: $this->types,
                points: $this->points,
                arrays: $this->arrays->separateNestedPath($name, $path),
            )->assign(name: $slot, type: $cell->type, value: $cell->points);
        }

        return $this->applyArrayLifecycle(
            name: $name,
            previous: $snapshot,
            updated: $snapshot->replacePath($path, $cell),
            writtenPath: $path,
        );
    }

    /**
     * Retire only slots absent from the new snapshot. Check the original
     * sharing relations before discharging backing along a successful edit.
     * @param non-empty-list<int|string>|null $writtenPath
     */
    private function applyArrayLifecycle(string $name, ArraySnapshot $previous, ?ArraySnapshot $updated, ?array $writtenPath): self
    {
        if ($updated === null) {
            return $this->invalidate();
        }

        $removed = array_diff_key($previous->referenceLayout(), $updated->referenceLayout());

        return $this->retireArraySlots(
            name: $name,
            updated: $updated,
            slots: array_values($removed),
            writtenPath: $writtenPath,
        );
    }

    /** @param non-empty-list<int|string> $path */
    public function detachArrayPath(string $name, array $path): self
    {
        $snapshot = $this->arrays->valueOf($name);

        if ($this->isInvalidated() || $snapshot === null || !$this->independentArray($name)) {
            return $this->invalidate();
        }

        return $this->applyArrayLifecycle(
            name: $name,
            previous: $snapshot,
            updated: $snapshot->withoutPath($path),
            writtenPath: $snapshot->readPath($path) === null ? null : $path,
        );
    }

    /** A value write through an exact offset, not replacement of the array slot. */
    public function writeArrayElement(string $name, int|string $key, HeapCell $cell): self
    {
        $snapshot = $this->arrays->valueOf($name);

        if ($this->isInvalidated() || $snapshot === null) {
            return $this->invalidate();
        }

        if ($snapshot->hasReferences()) {
            return $this->writeReferencePath(name: $name, path: [$key], cell: $cell);
        }

        $updated = $snapshot->write($key, $cell);

        return $updated === null ? $this->invalidate() : $this->assign(
            name: $name,
            type: AbstractType::of(Kind::Array_),
            value: PointsToSet::unknown(),
            array: $updated,
        );
    }

    /** Detach an exact logical element when its reference group is safe. */
    public function detachArrayElement(string $name, int|string $key): self
    {
        return $this->detachArrayPath($name, [$key]);
    }

    /**
     * @param non-empty-list<int|string> $path
     */
    public function extractReferenceSubarray(string $target, string $source, array $path): self
    {
        $projected = $this->arrays->valueOf($source)?->projectSubarray($path);

        if ($this->isInvalidated() || $projected === null) {
            return $this->invalidate();
        }

        if (!$projected->hasReferences()) {
            return $this->assign(
                name: $target,
                type: AbstractType::of(Kind::Array_),
                value: PointsToSet::unknown(),
                array: $projected,
            );
        }

        if (!$this->canExtractReferences($target, $source)) {
            return $this->invalidate();
        }

        return $this->copyProjectedReferences(target: $target, source: $source, prefix: $path, projected: $projected);
    }

    private function canExtractReferences(string $target, string $source): bool
    {
        return $target !== $source && $this->independentArray($source)
            && !$this->arrays->hasPendingBacking($source) && !$this->hasElementReferences($target)
            && count($this->types->aliasRelations()->affectedByWrite($target)) === 1;
    }

    /** @param non-empty-list<int|string> $prefix */
    private function copyProjectedReferences(string $target, string $source, array $prefix, ArraySnapshot $projected): self
    {
        $prepared = $this->prepareReferenceCopy(target: $target, snapshot: $projected, requireLive: true);

        if ($prepared === null) {
            return $this->invalidate();
        }

        [$types, $points, $copy] = $prepared;
        $pairs = [];

        foreach ($projected->referencePaths() as $path) {
            $parent = array_slice(array: $path, offset: 0, length: -1);
            $pairs[ReferenceSlot::arrayBackingName($target, $parent)] = ReferenceSlot::arrayBackingName($source, [...$prefix, ...$parent]);
        }

        $arrays = $this->arrays->assign($target, $copy)->shareExtraction($pairs);

        return $this->withArrayFacts(types: $types, points: $points, arrays: $arrays);
    }

    /**
     * Insert a copy of a known source array under a distinct independent owner.
     * @param non-empty-list<int|string> $path
     * @param non-empty-list<int|string>|null $sourcePath
     */
    public function insertReferenceArray(string $target, array $path, string $source, ?array $sourcePath = null): self
    {
        $snapshot = $this->arrays->valueOf($target);
        $sourceArray = $this->arrays->valueOf($source);
        $projected = $sourcePath === null ? $sourceArray : $sourceArray?->projectSubarray($sourcePath);

        if ($snapshot === null || $projected === null || !$this->canInsertReferences($target, $source)) {
            return $this->invalidate();
        }

        if ($snapshot->hasReferenceSlot(ReferenceSlot::arrayPathStorageName($target, $path))) {
            return $this->invalidate();
        }

        $updated = $snapshot->replacePath($path, HeapCell::forArray($projected->withoutReferences()));
        $state = $this->applyArrayLifecycle(name: $target, previous: $snapshot, updated: $updated, writtenPath: $path);

        return $state->bindInsertedReferences(
            target: $target,
            prefix: $path,
            origin: [$source, $sourcePath ?? []],
            projected: $projected,
        );
    }

    private function canInsertReferences(string $target, string $source): bool
    {
        return !$this->isInvalidated() && $target !== $source && $this->independentArray($target)
            && $this->independentArray($source) && !$this->arrays->hasPendingBacking($target)
            && !$this->arrays->hasPendingBacking($source);
    }

    /**
     * @param non-empty-list<int|string> $prefix
     * @param array{string, list<int|string>} $origin
     */
    private function bindInsertedReferences(string $target, array $prefix, array $origin, ArraySnapshot $projected): self
    {
        $state = $this->bindProjectedSlots(target: $target, prefix: $prefix, projected: $projected);

        if ($state->isInvalidated()) {
            return $state;
        }

        $pairs = self::projectedBackingPairs(target: $target, prefix: $prefix, origin: $origin, projected: $projected);

        return $state->withArrayFacts(
            types: $state->types,
            points: $state->points,
            arrays: $state->arrays->shareExtraction($pairs),
        );
    }

    /** @param non-empty-list<int|string> $prefix */
    private function bindProjectedSlots(string $target, array $prefix, ArraySnapshot $projected): self
    {
        if ($this->isInvalidated()) {
            return $this;
        }

        $state = $this;

        foreach ($projected->referencePaths() as $slot => $path) {
            if (!self::eligibleCopyGroup(aliases: $state->types->aliasRelations(), slot: $slot, requireLive: true)) {
                return $this->invalidate();
            }

            $destination = [...$prefix, ...$path];
            $newSlot = ReferenceSlot::arrayPathStorageName($target, $destination);
            $state = $state->registerReferencePath($target, $destination)->bindReference($newSlot, $slot);

            if ($state->isInvalidated()) {
                return $state;
            }
        }

        return $state;
    }

    /**
     * @param non-empty-list<int|string> $prefix
     * @param array{string, list<int|string>} $origin
     * @return array<string, string>
     */
    private static function projectedBackingPairs(string $target, array $prefix, array $origin, ArraySnapshot $projected): array
    {
        $pairs = [];

        foreach ($projected->referencePaths() as $path) {
            $parent = array_slice(array: $path, offset: 0, length: -1);
            $pairs[ReferenceSlot::arrayBackingName($target, [...$prefix, ...$parent])]
                = ReferenceSlot::arrayBackingName($origin[0], [...$origin[1], ...$parent]);
        }

        return $pairs;
    }

    /**
     * Bind only already-resolved explicit source slots; no physical copy
     * edges are introduced by construction of a fresh literal.
     * @param list<string> $sources
     */
    public function assignExplicitReferenceLiteral(string $target, ReferenceLiteralPlan $plan, array $sources): self
    {
        if (count($sources) !== count($plan->explicitEntries)
            || !$this->canAssignExplicitSources($target, $sources) || !$this->validLiteralSources($target, $plan)) {
            return $this->invalidate();
        }

        $state = $this->assignReferenceLiteral($target, new ReferenceLiteralPlan($plan->snapshot, []));

        foreach ($plan->explicitEntries as $index => $entry) {
            $source = $sources[$index] ?? null;

            if ($source === null || $state->isInvalidated()) {
                return $this->invalidate();
            }

            $slot = ReferenceSlot::arrayPathStorageName($target, $entry->path);
            $state = $state->registerReferencePath($target, $entry->path)->bindReference($slot, $source);
        }

        return $state->isInvalidated() ? $state : $state->bindLiteralEntries($target, $plan);
    }

    /** @param list<string> $sources */
    private function canAssignExplicitSources(string $target, array $sources): bool
    {
        foreach ($sources as $source) {
            $type = $this->types->typeOf($source);

            if ($source === $target || $type->isUnknown() || $type->contains(Kind::Array_)
                || $this->points->pointsTo($source)->isUnknown || $this->touchesPendingReference($source)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $explicitSources */
    public function assignUnpackedLiteral(string $target, ArrayUnpackPlan $plan, array $explicitSources = []): self
    {
        $literal = new ReferenceLiteralPlan(
            snapshot: $plan->snapshot,
            entries: array_values($plan->entries),
            explicitEntries: array_values($plan->explicitEntries),
        );

        if (!$this->canAssignExplicitSources($target, array_values($plan->references))) {
            return $this->invalidate();
        }

        $state = $this->assignExplicitReferenceLiteral(
            target: $target,
            plan: new ReferenceLiteralPlan(snapshot: $plan->snapshot, entries: [], explicitEntries: $literal->explicitEntries),
            sources: $explicitSources,
        );

        if (!$this->validLiteralSources($target, $literal)) {
            return $this->invalidate();
        }

        foreach ($plan->references as $key => $source) {
            if ($state->isInvalidated()) {
                return $state;
            }

            $slot = ReferenceSlot::arrayStorageName($target, $key);
            $state = $state->registerReferenceElement($target, $key)->bindReference($slot, $source);
        }

        return $state->isInvalidated() ? $state : $state->bindLiteralEntries($target, $literal);
    }

    public function assignReferenceLiteral(string $target, ReferenceLiteralPlan $plan): self
    {
        if ($this->isInvalidated() || $plan->explicitEntries !== [] || $this->hasElementReferences($target)
            || count($this->types->aliasRelations()->affectedByWrite($target)) !== 1) {
            return $this->invalidate();
        }

        if (!$this->validLiteralSources($target, $plan)) {
            return $this->invalidate();
        }

        $state = $this->assign(
            name: $target,
            type: AbstractType::of(Kind::Array_),
            value: PointsToSet::unknown(),
            array: $plan->snapshot,
        );

        return $state->bindLiteralEntries($target, $plan);
    }

    private function validLiteralSources(string $target, ReferenceLiteralPlan $plan): bool
    {
        foreach ($plan->entries as $entry) {
            if ($entry->source === $target || !$this->independentArray($entry->source)
                || $this->arrays->hasPendingBacking($entry->source)) {
                return false;
            }
        }

        return true;
    }

    private function bindLiteralEntries(string $target, ReferenceLiteralPlan $plan): self
    {
        $state = $this;
        $pairs = [];

        foreach ($plan->entries as $entry) {
            $state = $state->bindProjectedSlots(target: $target, prefix: $entry->path, projected: $entry->projected);

            if ($state->isInvalidated()) {
                return $state;
            }

            $pairs += self::projectedBackingPairs(
                target: $target,
                prefix: $entry->path,
                origin: [$entry->source, $entry->sourcePath],
                projected: $entry->projected,
            );
        }

        return $state->withArrayFacts(
            types: $state->types,
            points: $state->points,
            arrays: $state->arrays->shareExtraction($pairs),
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

        $prepared = $this->prepareReferenceCopy($target, $snapshot);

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
        return $arrays->markNestedCopy(target: $target, source: $source, paths: $copy->referencePaths());
    }

    /** @return array{TypeEnvironment, PointsToState, ArraySnapshot}|null */
    private function prepareReferenceCopy(string $target, ArraySnapshot $snapshot, bool $requireLive = false): ?array
    {
        $copy = $snapshot->withoutReferences();
        $types = $this->types->assign($target, AbstractType::of(Kind::Array_));
        $points = $this->points->assign($target, PointsToSet::unknown());
        $aliases = $this->types->aliasRelations();

        foreach ($snapshot->referencePaths() as $slot => $path) {
            $definite = count($aliases->definiteWriteTargets($slot));

            if (!self::eligibleCopyGroup(aliases: $aliases, slot: $slot, requireLive: $requireLive || count($path) > 1)) {
                return null;
            }

            if ($definite === 1) {
                continue;
            }

            $newSlot = ReferenceSlot::arrayPathStorageName($target, $path);
            $copy = $copy->withPathReference($path, $newSlot);

            if ($copy === null) {
                return null;
            }

            $types = $types->bindReference($newSlot, $slot);
            $points = $points->assign($newSlot, $points->pointsTo($slot));
        }

        return [$types, $points, $copy];
    }

    private static function eligibleCopyGroup(LocalAliasRelations $aliases, string $slot, bool $requireLive): bool
    {
        $definite = count($aliases->definiteWriteTargets($slot));

        return $definite === count($aliases->affectedByWrite($slot)) && (!$requireLive || $definite > 1);
    }

    /** Registers a certified, initialized singleton property as a logical slot. */
    public function hasPropertyReference(MemoryLocation $location): bool
    {
        return isset($this->referenceProperties[ReferenceSlot::heapStorageName($location)]);
    }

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
    /**
     * Refine a proven independent, reference-free array on a control-flow edge.
     * This does not separate backing, retire slots or propagate a write.
     */
    public function withRefinedArray(string $name, ArraySnapshot $snapshot): self
    {
        if (!$this->independentArray($name) || $this->hasElementReferences($name)
            || $snapshot->hasReferences()) {
            return $this;
        }

        return $this->withArrayFacts(types: $this->types, points: $this->points, arrays: $this->arrays->assign($name, $snapshot));
    }

    /**
     * Restrict one independent local to a possible receiver alternative.
     * The caller enumerates every possible class/region pair from a finite
     * object receiver set; this is not a write or a new allocation proof.
     */
    public function receiverAlternative(string $name, AbstractType $type, HeapRegion $region): ?self
    {
        if ($this->isInvalidated() || count($this->types->aliasRelations()->affectedByWrite($name)) !== 1
            || $this->arrays->hasPendingBacking($name) || isset($this->referenceProperties[$name])
            || str_starts_with($name, '$:array:') || !$this->supportsReceiverRegion($name, $region)) {
            return null;
        }

        $types = $this->types->narrow($name, $type);

        if ($types === null) {
            return null;
        }

        return new self(
            types: $types,
            points: $this->points->assign($name, PointsToSet::region($region)),
            heap: $this->heap,
            escapes: $this->escapes,
            arrays: $this->arrays,
            referenceProperties: $this->referenceProperties,
        );
    }

    private function supportsReceiverRegion(string $name, HeapRegion $region): bool
    {
        $points = $this->points->pointsTo($name);

        if ($region->kind !== HeapRegionKind::Object_ || $points->isUnknown || $points->mayBeNonHeap) {
            return false;
        }

        foreach ($points->regions() as $candidate) {
            if ($candidate->equivalent($region)) {
                return true;
            }
        }

        return false;
    }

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
        if ($this === $other) {
            return true;
        }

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
