<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Immutable reference relations and value facts across local and heap slots.
 *
 * Preconditions: initially independent logical slots; every reference event
 * is recorded. Heap cells must be resolved singleton locations; array storage
 * identity and copy-time reference sharing require external proof.
 * Thread-safety: immutable.
 * Side effects: none; unknown exposure or resource exhaustion saturates.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\HeapCell;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Core\Semantic\ReferenceCellState;
 * use KaririCode\Parser\Core\Semantic\ReferenceSlot;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $total = ReferenceSlot::local('$total');
 * $alias = ReferenceSlot::local('$alias');
 * $integer = new HeapCell(AbstractType::of(AbstractTypeKind::Integer), PointsToSet::nonHeap());
 *
 * // $alias =& $total; $alias = 10;
 * $state = ReferenceCellState::empty()->bind($alias, $total)->write($alias, $integer);
 *
 * assert($state->mustAlias($total, $alias));
 * assert($state->read($total)->equivalent($integer));
 * ```
 *
 * References: must/may reference relations and strong/weak updates.
 *
 * @experimental
 */
final readonly class ReferenceCellState
{
    private const int MAX_PAIRS = 1024;
    private const int MAX_FACTS = 1024;

    /** @param array<string, HeapCell> $facts */
    private function __construct(
        private LocalAliasRelations $aliases,
        private array $facts,
        public bool $isSaturated = false,
    ) {}

    public static function empty(): self
    {
        return new self(LocalAliasRelations::empty(), []);
    }

    public function invalidate(): self
    {
        return $this->isSaturated ? $this : new self(aliases: LocalAliasRelations::empty(), facts: [], isSaturated: true);
    }

    public function read(ReferenceSlot $slot): HeapCell
    {
        return $this->facts[$slot->aliasKey()] ?? HeapCell::unknown();
    }

    public function mustAlias(ReferenceSlot $left, ReferenceSlot $right): bool
    {
        return $left->equivalent($right)
            || (!$this->isSaturated && $this->aliases->mustAlias($left->aliasKey(), $right->aliasKey()));
    }

    public function mayAlias(ReferenceSlot $left, ReferenceSlot $right): bool
    {
        return $this->isSaturated || $this->aliases->mayAlias($left->aliasKey(), $right->aliasKey());
    }

    /** Ordinary value assignment: update definite aliases, weakly update possible ones. */
    public function write(ReferenceSlot $slot, HeapCell $value): self
    {
        if ($value->type->isBottom()) {
            throw new \InvalidArgumentException('A reachable reference cell cannot contain bottom');
        }

        if ($this->isSaturated) {
            return $this;
        }

        $key = $slot->aliasKey();
        $definite = array_fill_keys($this->aliases->definiteWriteTargets($key), true);
        $facts = $this->facts;

        foreach ($this->aliases->affectedByWrite($key) as $target) {
            $updated = isset($definite[$target]) ? $value : ($facts[$target] ?? HeapCell::unknown())->join($value);
            self::store(facts: $facts, key: $target, value: $updated);
        }

        return self::bounded($this->aliases, $facts);
    }

    /** Reference assignment: rebind the destination without writing former aliases. */
    public function bind(ReferenceSlot $target, ReferenceSlot $source): self
    {
        if ($this->isSaturated || $target->equivalent($source)) {
            return $this;
        }

        $key = $target->aliasKey();
        $aliases = $this->aliases->bind($key, $source->aliasKey());
        $facts = $this->facts;
        self::store(facts: $facts, key: $key, value: $this->read($source));

        return self::bounded($aliases, $facts);
    }

    /** Unset one slot; the rest of the reference group survives. */
    public function detach(ReferenceSlot $slot): self
    {
        if ($this->isSaturated) {
            return $this;
        }

        $key = $slot->aliasKey();
        $facts = $this->facts;
        unset($facts[$key]);

        return new self($this->aliases->detach($key), $facts);
    }

    /**
     * Copy a value into a fresh independent storage slot; this is not reference
     * binding. Caller must prove the source element is copied by value.
     */
    public function copyValue(ReferenceSlot $target, ReferenceSlot $source): self
    {
        return $this->write($target, $this->read($source));
    }

    public function join(self $other): self
    {
        if ($this->isSaturated || $other->isSaturated) {
            return $this->invalidate();
        }

        $aliases = $this->aliases->join($other->aliases);
        $facts = [];

        foreach (array_intersect_key($this->facts, $other->facts) as $key => $value) {
            self::store(facts: $facts, key: $key, value: $value->join($other->facts[$key]));
        }

        return self::bounded($aliases, $facts);
    }

    public function equivalent(self $other): bool
    {
        if ($this->isSaturated !== $other->isSaturated || !$this->aliases->equivalent($other->aliases)) {
            return false;
        }

        if (count($this->facts) !== count($other->facts)) {
            return false;
        }

        foreach ($this->facts as $key => $value) {
            $candidate = $other->facts[$key] ?? null;

            if ($candidate === null || !$value->equivalent($candidate)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, HeapCell> $facts */
    private static function bounded(LocalAliasRelations $aliases, array $facts): self
    {
        return $aliases->pairCount() > self::MAX_PAIRS || count($facts) > self::MAX_FACTS
            ? self::empty()->invalidate() : new self($aliases, $facts);
    }

    /** @param array<string, HeapCell> $facts */
    private static function store(array &$facts, string $key, HeapCell $value): void
    {
        if ($value->isUnknown()) {
            unset($facts[$key]);
        } else {
            $facts[$key] = $value;
        }
    }
}
