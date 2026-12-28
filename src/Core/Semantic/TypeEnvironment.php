<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Immutable product of local value types and reference-slot relationships.
 *
 * Preconditions: one lexical scope; absence denotes unknown, not undefined.
 * An impossible state is represented by null outside this environment.
 * Unknown aliases permanently disable precise facts for this invocation.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\TypeEnvironment;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $integer = AbstractType::of(AbstractTypeKind::Integer);
 * $types = TypeEnvironment::empty()
 *     ->assign('$a', $integer)
 *     ->bindReference('$b', '$a')
 *     ->assign('$b', AbstractType::of(AbstractTypeKind::String_));   // writes $a too
 *
 * assert($types->typeOf('$a')->equivalent(AbstractType::of(AbstractTypeKind::String_)));
 * assert($types->typeOf('$unknown')->isUnknown());
 * ```
 *
 * References: pointwise product lattices and strong/weak updates.
 *
 * @experimental
 */
final readonly class TypeEnvironment
{
    private const int MAX_ALIAS_PAIRS = 1024;
    private const int MAX_KEY_FACTS = 128;
    public const int MAX_KEY_CANDIDATES = 8;

    /**
     * @param array<string, AbstractType> $facts
     * @param array<string, non-empty-list<int|string>> $keyFacts
     */
    private function __construct(
        private array $facts,
        private LocalAliasRelations $aliases,
        public bool $hasUnknownAliases = false,
        private array $keyFacts = [],
    ) {}

    public static function empty(): self
    {
        return new self([], LocalAliasRelations::empty());
    }

    public function invalidateAliases(): self
    {
        return $this->hasUnknownAliases ? $this : new self(facts: [], aliases: LocalAliasRelations::empty(), hasUnknownAliases: true);
    }

    public function isQuarantined(): bool
    {
        return $this->hasUnknownAliases;
    }

    public function quarantine(): self
    {
        return $this->invalidateAliases();
    }

    public function withoutFacts(): self
    {
        return $this->hasUnknownAliases ? $this : new self([], $this->aliases);
    }

    /** Consumers must reject quarantined states before using the relation. */
    public function aliasRelations(): LocalAliasRelations
    {
        return $this->aliases;
    }

    public function typeOf(string $variable): AbstractType
    {
        return $this->facts[$variable] ?? AbstractType::unknown();
    }

    /** @return non-empty-list<int|string>|null */
    public function keyCandidates(string $variable): ?array
    {
        return $this->hasUnknownAliases || count($this->aliases->affectedByWrite($variable)) !== 1
            ? null : ($this->keyFacts[$variable] ?? null);
    }

    /** @param non-empty-list<int|string>|null $keys */
    public function assign(string $variable, AbstractType $type, ?array $keys = null): self
    {
        if (!str_starts_with($variable, '$') || $variable === '$') {
            throw new \InvalidArgumentException('A local variable name must include its dollar prefix');
        }

        if ($type->isBottom()) {
            throw new \InvalidArgumentException('An impossible type cannot be assigned to a reachable environment');
        }

        if ($this->hasUnknownAliases) {
            return $this;
        }

        $facts = $this->facts;
        $definite = array_fill_keys($this->aliases->definiteWriteTargets($variable), true);

        foreach ($this->aliases->affectedByWrite($variable) as $target) {
            $updated = isset($definite[$target]) ? $type : $this->typeOf($target)->join($type);
            self::store(facts: $facts, variable: $target, type: $updated);
        }

        return new self(facts: $facts, aliases: $this->aliases, keyFacts: $this->updatedKeys($variable, $keys));
    }

    /**
     * @param non-empty-list<int|string>|null $keys
     * @return array<string, non-empty-list<int|string>>
     */
    private function updatedKeys(string $variable, ?array $keys): array
    {
        $keyFacts = $this->keyFacts;

        foreach ($this->aliases->affectedByWrite($variable) as $target) {
            unset($keyFacts[$target]);
        }

        if ($keys !== null && count($this->aliases->affectedByWrite($variable)) === 1) {
            $bounded = self::boundedKeys($keys);

            if ($bounded !== null) {
                $keyFacts[$variable] = $bounded;
            }
        }

        ksort($keyFacts, SORT_STRING);

        return count($keyFacts) > self::MAX_KEY_FACTS ? [] : $keyFacts;
    }

    /**
     * @param non-empty-list<int|string> $keys
     * @return non-empty-list<int|string>|null
     */
    private static function boundedKeys(array $keys): ?array
    {
        $keys = array_keys(array_fill_keys($keys, true));
        sort($keys, SORT_STRING);

        return $keys === [] || count($keys) > self::MAX_KEY_CANDIDATES ? null : $keys;
    }

    public function bindReference(string $target, string $source): self
    {
        if ($this->hasUnknownAliases) {
            return $this;
        }

        $aliases = $this->aliases->bind($target, $source);

        if ($aliases->pairCount() > self::MAX_ALIAS_PAIRS) {
            return $this->invalidateAliases();
        }

        $facts = $this->facts;
        self::store(facts: $facts, variable: $target, type: $this->typeOf($source));

        return new self($facts, $aliases);
    }

    public function detachReference(string $variable): self
    {
        if ($this->hasUnknownAliases) {
            return $this;
        }

        $facts = $this->facts;
        unset($facts[$variable]);

        $keyFacts = $this->keyFacts;
        unset($keyFacts[$variable]);

        return new self(facts: $facts, aliases: $this->aliases->detach($variable), keyFacts: $keyFacts);
    }

    public function forget(string $variable): self
    {
        return $this->assign($variable, AbstractType::unknown());
    }

    public function narrow(string $variable, AbstractType $constraint): ?self
    {
        if ($this->hasUnknownAliases) {
            return $constraint->isBottom() ? null : $this;
        }

        $targets = $this->aliases->definiteWriteTargets($variable);
        $type = $constraint;

        foreach ($targets as $target) {
            $type = $type->meet($this->typeOf($target));
        }

        if ($type->isBottom()) {
            return null;
        }

        $facts = $this->facts;

        foreach ($targets as $target) {
            self::store(facts: $facts, variable: $target, type: $type);
        }

        return new self(facts: $facts, aliases: $this->aliases, keyFacts: $this->keyFacts);
    }

    public function join(self $other): self
    {
        if ($this->hasUnknownAliases || $other->hasUnknownAliases) {
            return $this->invalidateAliases();
        }

        $aliases = $this->aliases->join($other->aliases);

        if ($aliases->pairCount() > self::MAX_ALIAS_PAIRS) {
            return $this->invalidateAliases();
        }

        $facts = [];

        foreach (array_intersect_key($this->facts, $other->facts) as $variable => $left) {
            self::store(facts: $facts, variable: $variable, type: $left->join($other->typeOf($variable)));
        }

        $keyFacts = [];

        foreach (array_intersect_key($this->keyFacts, $other->keyFacts) as $variable => $keys) {
            $joined = self::boundedKeys([...$keys, ...$other->keyFacts[$variable]]);

            if ($joined !== null) {
                $keyFacts[$variable] = $joined;
            }
        }

        return new self(facts: $facts, aliases: $aliases, keyFacts: $keyFacts);
    }

    public function equivalent(self $other): bool
    {
        if ($this === $other) {
            return true;
        }

        if ($this->hasUnknownAliases !== $other->hasUnknownAliases || count($this->facts) !== count($other->facts)) {
            return false;
        }

        if (!$this->aliases->equivalent($other->aliases) || $this->keyFacts !== $other->keyFacts) {
            return false;
        }

        foreach ($this->facts as $variable => $type) {
            if (!$type->equivalent($other->typeOf($variable))) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, AbstractType> $facts */
    private static function store(array &$facts, string $variable, AbstractType $type): void
    {
        if ($type->isUnknown()) {
            unset($facts[$variable]);
        } else {
            $facts[$variable] = $type;
        }
    }
}
