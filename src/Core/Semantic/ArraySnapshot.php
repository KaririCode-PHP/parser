<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\ArrayKeyPresence;

/**
 * Immutable bounded open or closed array shape with required and optional keys.
 *
 * Preconditions: all reference paths belong to the root snapshot;
 * logical element names are synchronized by HeapFlowState. Iteration order
 * is retained only when established on every incoming path.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\ArraySnapshot;
 * use KaririCode\Parser\Core\Semantic\HeapCell;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 * use KaririCode\Parser\Enum\ArrayKeyPresence;
 *
 * $price = new HeapCell(AbstractType::of(AbstractTypeKind::Integer), PointsToSet::nonHeap());
 *
 * $order = ArraySnapshot::empty()->write('price', $price);
 * assert($order !== null);
 * assert($order->read('price')?->type->contains(AbstractTypeKind::Integer));
 * assert($order->presence('price') === ArrayKeyPresence::Required);
 * assert($order->presence('coupon') === ArrayKeyPresence::Absent);
 * ```
 *
 * References: PHP array value semantics and copy-on-write abstraction.
 *
 * @experimental
 */
final readonly class ArraySnapshot
{
    public const int MAX_DEPTH = 8;
    private const int MAX_CELLS = 128;
    private const int MAX_TREE_CELLS = 512;

    /**
     * @param array<int|string, HeapCell> $cells
     * @param array<string, non-empty-list<int|string>> $referencePaths
     * @param array<int|string, true> $optionalKeys
     * @param array<int|string, true> $absentKeys
     */
    private function __construct(
        private array $cells,
        private array $referencePaths = [],
        private bool $orderKnown = true,
        private array $optionalKeys = [],
        private ?HeapCell $integerRest = null,
        private ?HeapCell $stringRest = null,
        private array $absentKeys = [],
    ) {}

    public static function empty(): self
    {
        return new self([]);
    }

    /** @return array<int|string, HeapCell>|null */
    public function orderedCells(): ?array
    {
        return !$this->isOpen() && $this->orderKnown && $this->optionalKeys === [] ? $this->cells : null;
    }

    public function isOpen(): bool
    {
        return $this->integerRest !== null || $this->stringRest !== null;
    }

    public function additionalCell(int|string $key): ?HeapCell
    {
        $key = array_key_first([$key => true]);

        return is_int($key) ? $this->integerRest : $this->stringRest;
    }

    public function presence(int|string $key): ArrayKeyPresence
    {
        if (isset($this->optionalKeys[$key])) {
            return ArrayKeyPresence::Optional;
        }

        if (isset($this->cells[$key])) {
            return ArrayKeyPresence::Required;
        }

        return $this->readIfPresent($key) === null ? ArrayKeyPresence::Absent : ArrayKeyPresence::Optional;
    }

    /** Value conditional on key presence; not a safe unconditional read. */
    public function readIfPresent(int|string $key): ?HeapCell
    {
        return $this->cells[$key] ?? (isset($this->absentKeys[$key]) ? null : $this->additionalCell($key));
    }

    public function read(int|string $key): ?HeapCell
    {
        return isset($this->optionalKeys[$key]) ? null : ($this->cells[$key] ?? null);
    }

    /**
     * Restrict a known reference-free path without simulating an offset write.
     * All intermediate parents must be definitely present, exact known arrays.
     * Null denotes an impossible branch (or an unsupported reference layout).
     *
     * @param non-empty-list<int|string> $path
     */
    public function refinePath(array $path, AbstractType $constraint, bool $allowAbsent): ?self
    {
        if ($this->hasReferences()) {
            return null;
        }

        $key = $path[0];
        $tail = array_slice($path, 1);

        if ($tail === []) {
            return $this->refineKey(key: $key, constraint: $constraint, allowAbsent: $allowAbsent);
        }

        $parent = $this->read($key);
        $child = $parent?->array?->refinePath(path: $tail, constraint: $constraint, allowAbsent: $allowAbsent);

        return $parent === null || $child === null ? null : $this->withRefinedCell(
            key: $key,
            cell: new HeapCell(type: $parent->type, points: $parent->points, array: $child),
            optional: false,
        );
    }

    private function refineKey(int|string $key, AbstractType $constraint, bool $allowAbsent): ?self
    {
        $cell = $this->readIfPresent($key);
        $mayBeAbsent = $allowAbsent && $this->presence($key) !== ArrayKeyPresence::Required;

        if ($cell === null) {
            return $mayBeAbsent ? $this : null;
        }

        $type = $cell->type->meet($constraint);

        if ($type->isBottom()) {
            return $mayBeAbsent ? $this->withoutElement($key) : null;
        }

        $points = $type->contains(Kind::Object_) || $type->contains(Kind::Array_)
            ? $cell->points : PointsToSet::nonHeap();

        return $this->withRefinedCell(
            key: $key,
            cell: new HeapCell(type: $type, points: $points, array: $type->contains(Kind::Array_) ? $cell->array : null),
            optional: $mayBeAbsent,
        );
    }

    private function withRefinedCell(int|string $key, HeapCell $cell, bool $optional): self
    {
        $cells = $this->cells;
        $cells[$key] = $cell;
        $keys = $this->optionalKeys;

        if ($optional) {
            $keys[$key] = true;
        } else {
            unset($keys[$key]);
        }

        $absent = $this->absentKeys;
        unset($absent[$key]);
        $updated = new self(
            cells: $cells,
            orderKnown: $this->orderKnown,
            optionalKeys: $keys,
            integerRest: $this->integerRest,
            stringRest: $this->stringRest,
            absentKeys: $absent,
        );

        return $updated->withinBudget() ? $updated : $this;
    }

    /** @param non-empty-list<int|string> $keys */
    public function readCandidates(array $keys): ?HeapCell
    {
        if (count($keys) > TypeEnvironment::MAX_KEY_CANDIDATES) {
            return null;
        }

        /** @var HeapCell|null $result Psalm loses the type of a loop's accumulator that starts as null (E-077). */
        $result = null;

        foreach ($keys as $key) {
            $cell = $this->read($key);

            if ($cell === null) {
                return null;
            }

            $result = $result === null ? $cell : $result->join($cell);
        }

        return $result;
    }

    /** @param non-empty-list<int|string> $keys */
    public function writeCandidates(array $keys, HeapCell $cell): ?self
    {
        if ($this->hasReferences() || count($keys) > TypeEnvironment::MAX_KEY_CANDIDATES) {
            return null;
        }

        /** @var self|null $result Psalm loses the type of a loop's accumulator that starts as null (E-077). */
        $result = null;

        foreach ($keys as $key) {
            $alternative = $this->write($key, $cell);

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

    public function write(int|string $key, HeapCell $cell): ?self
    {
        if ($this->hasReferences() || !$this->acceptsCell($cell)) {
            return null;
        }

        $cells = $this->cells;
        $cells[$key] = $cell;
        $optional = $this->optionalKeys;
        unset($optional[$key]);
        $absent = $this->absentKeys;
        unset($absent[$key]);
        $updated = new self(
            cells: $cells,
            orderKnown: $this->orderKnown,
            optionalKeys: $optional,
            integerRest: $this->integerRest,
            stringRest: $this->stringRest,
            absentKeys: $absent,
        );

        return $updated->withinBudget() ? $updated : null;
    }

    /**
     * One write at an unknown integer or integer/string key. Existing keys
     * retain presence, but matching values may be overwritten.
     */
    public function writeUnknown(HeapCell $cell, bool $integerOnly): ?self
    {
        if ($this->hasReferences() || $cell->type->contains(Kind::Array_) || !$this->acceptsCell($cell)) {
            return null;
        }

        $cells = $this->weakCells($cell, $integerOnly);
        $absent = $integerOnly ? array_filter(array: $this->absentKeys, callback: 'is_string', mode: ARRAY_FILTER_USE_KEY) : [];
        $updated = new self(
            cells: $cells,
            orderKnown: false,
            optionalKeys: $this->optionalKeys,
            integerRest: self::joinTail($this->integerRest, $cell),
            stringRest: $integerOnly ? $this->stringRest : self::joinTail($this->stringRest, $cell),
            absentKeys: $absent,
        );

        return $updated->withinBudget() ? $updated : null;
    }

    /** @return array<int|string, HeapCell> */
    private function weakCells(HeapCell $cell, bool $integerOnly): array
    {
        $cells = $this->cells;

        foreach ($cells as $key => $old) {
            if (!$integerOnly || is_int($key)) {
                $cells[$key] = $old->join($cell);
            }
        }

        return $cells;
    }

    private function acceptsCell(HeapCell $cell): bool
    {
        if (!$cell->type->contains(Kind::Array_)) {
            return $cell->array === null;
        }

        return !($cell->array?->hasReferences() ?? false);
    }

    private function withinBudget(): bool
    {
        return count($this->cells) + count($this->absentKeys) <= self::MAX_CELLS
            && $this->depth() <= self::MAX_DEPTH
            && $this->treeCells() <= self::MAX_TREE_CELLS;
    }

    public function depth(): int
    {
        $depth = 1;

        foreach ($this->cells as $cell) {
            $depth = max($depth, 1 + ($cell->array?->depth() ?? 0));
        }

        return $depth;
    }

    public function treeCells(): int
    {
        $size = count($this->cells) + count($this->absentKeys)
            + ($this->integerRest === null ? 0 : 1) + ($this->stringRest === null ? 0 : 1);

        foreach ($this->cells as $cell) {
            $size += $cell->array?->treeCells() ?? 0;
        }

        return $size;
    }

    public function hasNestedValues(): bool
    {
        foreach ($this->cells as $cell) {
            if ($cell->type->contains(Kind::Array_)) {
                return true;
            }
        }

        return false;
    }

    /** @param non-empty-list<int|string> $path */
    public function readPath(array $path): ?HeapCell
    {
        $key = $path[0];
        $cell = $this->read($key);

        $tail = array_slice($path, 1);

        return $tail === [] ? $cell : $cell?->array?->readPath($tail);
    }

    /** @param non-empty-list<int|string> $path */
    public function writePath(array $path, HeapCell $cell): ?self
    {
        $key = $path[0];

        $tail = array_slice($path, 1);

        if ($tail === []) {
            return $this->write($key, $cell);
        }

        if ($this->hasReferences()) {
            return null;
        }

        $child = $this->read($key)?->array?->writePath($tail, $cell);

        return $child === null ? null : $this->write($key, HeapCell::forArray($child));
    }

    /**
     * Project a known child value and rebase its paths, retaining source slot
     * identities until the transfer binds fresh destination slots.
     * @param non-empty-list<int|string> $path
     */
    public function projectSubarray(array $path): ?self
    {
        $child = $this->readPath($path)?->array;

        if ($child === null) {
            return null;
        }

        $prefix = array_map(static fn(int|string $key): int|string => array_key_first([$key => true]), $path);
        $projected = [];

        foreach ($this->referencePaths as $slot => $candidate) {
            if (array_slice(array: $candidate, offset: 0, length: count($prefix)) !== $prefix) {
                continue;
            }

            $relative = array_slice($candidate, count($prefix));

            if ($relative === []) {
                return null;
            }

            $projected[$slot] = $relative;
        }

        return new self(
            cells: $child->cells,
            referencePaths: $projected,
            orderKnown: $child->orderKnown,
            optionalKeys: $child->optionalKeys,
            integerRest: $child->integerRest,
            stringRest: $child->stringRest,
            absentKeys: $child->absentKeys,
        );
    }

    private function containsOpenShape(): bool
    {
        if ($this->isOpen()) {
            return true;
        }

        foreach ($this->cells as $cell) {
            if ($cell->array?->containsOpenShape() ?? false) {
                return true;
            }
        }

        return false;
    }

    public function hasNestedReferences(): bool
    {
        return $this->nestedReferencePaths() !== [];
    }

    public function hasReferences(): bool
    {
        return $this->referencePaths !== [];
    }

    /** @return array<string, string> */
    public function referenceLayout(): array
    {
        $layout = [];

        foreach ($this->referencePaths as $slot => $_path) {
            $layout[$slot] = $slot;
        }

        return $layout;
    }

    /** @return array<string, non-empty-list<int|string>> */
    public function referencePaths(): array
    {
        return $this->referencePaths;
    }

    /** @param non-empty-list<int|string> $path */
    public function withPathReference(array $path, string $slot): ?self
    {
        $cell = $this->readPath($path);

        if ($this->containsOpenShape() || $cell === null || $cell->type->contains(Kind::Array_)) {
            return null;
        }

        $normalized = array_map(static fn(int|string $key): int|string => array_key_first([$key => true]), $path);
        if (isset($this->referencePaths[$slot]) && $this->referencePaths[$slot] !== $normalized) {
            return null;
        }

        $paths = array_filter($this->referencePaths, static fn(array $candidate): bool => $candidate !== $normalized);
        $paths[$slot] = $normalized;
        ksort($paths, SORT_STRING);

        return new self(cells: $this->cells, referencePaths: $paths, orderKnown: $this->orderKnown, optionalKeys: $this->optionalKeys);
    }

    /** @param non-empty-list<int|string> $path */
    public function withNestedReference(array $path, string $slot): ?self
    {
        return count($path) < 2 ? null : $this->withPathReference($path, $slot);
    }

    /** @return array<string, non-empty-list<int|string>> */
    public function nestedReferencePaths(): array
    {
        return array_filter($this->referencePaths, static fn(array $path): bool => count($path) > 1);
    }

    public function hasNestedSlot(string $slot): bool
    {
        return isset($this->nestedReferencePaths()[$slot]);
    }

    public function hasReferenceSlot(string $slot): bool
    {
        return isset($this->referencePaths[$slot]);
    }

    /** Update an existing non-array leaf without changing the reference layout.
     * @param non-empty-list<int|string> $path
     */
    public function writeTrackedPath(array $path, HeapCell $cell): ?self
    {
        $old = $this->readPath($path);

        if ($old === null || $old->type->contains(Kind::Array_) || $cell->type->contains(Kind::Array_)) {
            return null;
        }

        $plain = $this->withoutReferences();
        $updated = $plain->writePath($path, $cell);

        return $updated === null ? null : new self(
            cells: $updated->cells,
            referencePaths: $this->referencePaths,
            orderKnown: $updated->orderKnown,
            optionalKeys: $updated->optionalKeys,
            integerRest: $updated->integerRest,
            stringRest: $updated->stringRest,
            absentKeys: $updated->absentKeys,
        );
    }

    /** @param non-empty-list<int|string> $path */
    public function withoutPath(array $path): ?self
    {
        $plain = $this->withoutReferences();
        $updated = $plain->removePathValue($path);

        return $updated === null ? null : $this->retainOutsidePath($path, $updated);
    }

    /** @param non-empty-list<int|string> $path */
    private function removePathValue(array $path): ?self
    {
        $key = $path[0];
        $tail = array_slice($path, 1);

        if ($tail === []) {
            return $this->withoutElement($key);
        }

        $child = $this->read($key)?->array?->removePathValue($tail);

        return $child === null ? null : $this->write($key, HeapCell::forArray($child));
    }

    /** Replace a non-reference path and retire all tracked descendants.
     * @param non-empty-list<int|string> $path
     */
    public function replacePath(array $path, HeapCell $cell): ?self
    {
        $plain = $this->withoutReferences();
        $updated = $plain->writePath($path, $cell);

        return $updated === null ? null : $this->retainOutsidePath($path, $updated);
    }

    /** @param non-empty-list<int|string> $path */
    private function retainOutsidePath(array $path, self $updated): self
    {
        $prefix = array_map(static fn(int|string $key): int|string => array_key_first([$key => true]), $path);
        $paths = $this->referencePaths;

        foreach ($paths as $slot => $candidate) {
            if (array_slice(array: $candidate, offset: 0, length: count($prefix)) === $prefix) {
                unset($paths[$slot]);
            }
        }

        return new self(
            cells: $updated->cells,
            referencePaths: $paths,
            orderKnown: $updated->orderKnown,
            optionalKeys: $updated->optionalKeys,
            integerRest: $updated->integerRest,
            stringRest: $updated->stringRest,
            absentKeys: $updated->absentKeys,
        );
    }

    public function writeReferenceFact(string $slot, HeapCell $cell): ?self
    {
        $path = $this->referencePaths[$slot] ?? null;

        return $path === null ? null : $this->writeTrackedPath($path, $cell);
    }

    /** @return array<int|string, string> */
    public function referenceSlots(): array
    {
        $slots = [];

        foreach ($this->referencePaths as $slot => $path) {
            if (count($path) === 1) {
                $slots[$path[0]] = $slot;
            }
        }

        ksort($slots, SORT_STRING);

        return $slots;
    }

    public function referenceSlot(int|string $key): ?string
    {
        return $this->referenceSlots()[$key] ?? null;
    }

    public function withReferenceSlot(int|string $key, string $slot): self
    {
        return $this->withPathReference([$key], $slot)
            ?? throw new \InvalidArgumentException('Reference requires an initialized non-array element');
    }

    public function withoutReferences(): self
    {
        return new self(
            cells: $this->cells,
            orderKnown: $this->orderKnown,
            optionalKeys: $this->optionalKeys,
            integerRest: $this->integerRest,
            stringRest: $this->stringRest,
            absentKeys: $this->absentKeys,
        );
    }

    public function withoutElement(int|string $key): self
    {
        $cells = $this->cells;
        $optional = $this->optionalKeys;
        unset($cells[$key], $optional[$key]);

        $absent = $this->absentKeys;

        if ($this->additionalCell($key) !== null) {
            $absent[$key] = true;
        }

        $updated = new self(
            cells: $cells,
            orderKnown: $this->orderKnown,
            optionalKeys: $optional,
            integerRest: $this->integerRest,
            stringRest: $this->stringRest,
            absentKeys: count($cells) + count($absent) > self::MAX_CELLS || $this->treeCells() >= self::MAX_TREE_CELLS ? [] : $absent,
        );

        return $this->retainOutsidePath([$key], $updated);
    }

    public function join(self $other): ?self
    {
        if ($this->referencePaths !== $other->referencePaths) {
            return null;
        }

        [$cells, $optional, $absent] = $this->joinShapeKeys($other);
        $joined = new self(
            cells: $cells,
            referencePaths: $this->referencePaths,
            orderKnown: $optional === [] && $this->orderKnown && $other->orderKnown && array_keys($this->cells) === array_keys($other->cells),
            optionalKeys: $optional,
            integerRest: self::joinTail($this->integerRest, $other->integerRest),
            stringRest: self::joinTail($this->stringRest, $other->stringRest),
            absentKeys: $absent,
        );

        return $joined->withinBudget() && $joined->hasRequiredReferences() ? $joined : null;
    }

    /** Join only tails describing the same normalized key category. */
    private static function joinTail(?HeapCell $left, ?HeapCell $right): ?HeapCell
    {
        if ($left === null) {
            return $right;
        }

        return $right === null ? $left : $left->join($right);
    }

    /** @return array{array<int|string, HeapCell>, array<int|string, true>, array<int|string, true>} */
    private function joinShapeKeys(self $other): array
    {
        $cells = [];
        $optional = [];
        $absent = [];
        $keys = array_keys($this->cells + $other->cells + $this->absentKeys + $other->absentKeys);

        foreach ($keys as $key) {
            $left = $this->readIfPresent($key);
            $right = $other->readIfPresent($key);

            if ($left === null && $right === null) {
                if ($this->additionalCell($key) !== null || $other->additionalCell($key) !== null) {
                    $absent[$key] = true;
                }

                continue;
            }

            $cells[$key] = $right === null ? $left : ($left?->join($right) ?? $right);

            if ($this->presence($key) !== ArrayKeyPresence::Required || $other->presence($key) !== ArrayKeyPresence::Required) {
                $optional[$key] = true;
            }
        }

        return [$cells, $optional, $absent];
    }

    private function hasRequiredReferences(): bool
    {
        foreach ($this->referencePaths as $path) {
            if ($this->readPath($path) === null) {
                return false;
            }
        }

        return true;
    }

    public function equivalent(self $other): bool
    {
        if ($this === $other) {
            return true;
        }

        if (!$this->sameOrder($other) || !$this->samePresence($other) || !$this->sameRest($other) || $this->referencePaths !== $other->referencePaths
            || !self::sameKeys($this->cells, $other->cells)) {
            return false;
        }

        foreach ($this->cells as $key => $cell) {
            if (!$cell->equivalent($other->cells[$key])) {
                return false;
            }
        }

        return true;
    }

    private function sameRest(self $other): bool
    {
        return count($this->absentKeys) === count($other->absentKeys)
            && array_diff_key($this->absentKeys, $other->absentKeys) === []
            && self::sameTail($this->integerRest, $other->integerRest)
            && self::sameTail($this->stringRest, $other->stringRest);
    }

    private static function sameTail(?HeapCell $left, ?HeapCell $right): bool
    {
        return $left === null ? $right === null
            : $right !== null && $left->equivalent($right);
    }

    private function samePresence(self $other): bool
    {
        return count($this->optionalKeys) === count($other->optionalKeys)
            && array_diff_key($this->optionalKeys, $other->optionalKeys) === [];
    }

    private function sameOrder(self $other): bool
    {
        return $this->orderKnown === $other->orderKnown
            && (!$this->orderKnown || array_keys($this->cells) === array_keys($other->cells));
    }

    public function containedPoints(): PointsToSet
    {
        $points = PointsToSet::nonHeap();

        foreach ([$this->integerRest, $this->stringRest] as $tail) {
            if ($tail !== null) {
                $points = $points->join($tail->points);
            }
        }

        foreach ($this->cells as $cell) {
            $points = $points->join($cell->array?->containedPoints() ?? $cell->points);
        }

        return $points;
    }

    /**
     * @param array<int|string, HeapCell> $left
     * @param array<int|string, HeapCell> $right
     */
    private static function sameKeys(array $left, array $right): bool
    {
        return count($left) === count($right) && array_diff_key($left, $right) === [];
    }
}
