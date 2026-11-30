<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

/**
 * Immutable product of local value types and reference-slot relationships.
 *
 * Preconditions: one lexical scope; absence denotes unknown, not undefined.
 * An impossible state is represented by null outside this environment.
 * Unknown aliases permanently disable precise facts for this invocation.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: TypeEnvironment::empty()->assign('$x', $type).
 * References: pointwise product lattices and strong/weak updates.
 */
final readonly class TypeEnvironment
{
    private const int MAX_ALIAS_PAIRS = 1024;

    /** @param array<string, AbstractType> $facts */
    private function __construct(
        private array $facts,
        private LocalAliasRelations $aliases,
        public bool $hasUnknownAliases = false,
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

    public function assign(string $variable, AbstractType $type): self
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

        return new self($facts, $this->aliases);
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

        return new self($facts, $this->aliases->detach($variable));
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

        return new self($facts, $this->aliases);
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

        return new self($facts, $aliases);
    }

    public function equivalent(self $other): bool
    {
        if ($this->hasUnknownAliases !== $other->hasUnknownAliases || count($this->facts) !== count($other->facts)) {
            return false;
        }

        if (!$this->aliases->equivalent($other->aliases)) {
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
