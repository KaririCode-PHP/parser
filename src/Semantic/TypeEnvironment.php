<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

/**
 * Sparse immutable map of local variables to abstract value types.
 *
 * Preconditions: one lexical scope; absence denotes unknown, not undefined.
 * An impossible state is represented by null outside this environment.
 * Quarantine is an absorbing loss of trust, distinct from empty facts.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: TypeEnvironment::empty()->assign('$x', $type).
 * References: pointwise product lattices and forward data-flow analysis.
 */
final readonly class TypeEnvironment
{
    /** @param array<string, AbstractType> $facts */
    private function __construct(private array $facts, private bool $quarantined = false) {}

    public static function empty(): self
    {
        return new self([]);
    }

    public function isQuarantined(): bool
    {
        return $this->quarantined;
    }

    public function quarantine(): self
    {
        return $this->quarantined ? $this : new self([], true);
    }

    public function withoutFacts(): self
    {
        return $this->quarantined ? $this : self::empty();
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

        if ($this->quarantined) {
            return $this;
        }

        $facts = $this->facts;

        if ($type->isUnknown()) {
            unset($facts[$variable]);
        } else {
            $facts[$variable] = $type;
        }

        return new self($facts);
    }

    public function forget(string $variable): self
    {
        return $this->assign($variable, AbstractType::unknown());
    }

    public function narrow(string $variable, AbstractType $constraint): ?self
    {
        if ($this->quarantined) {
            return $constraint->isBottom() ? null : $this;
        }

        $type = $this->typeOf($variable)->meet($constraint);

        return $type->isBottom() ? null : $this->assign($variable, $type);
    }

    public function join(self $other): self
    {
        if ($this->quarantined || $other->quarantined) {
            return $this->quarantine();
        }

        $facts = [];

        foreach (array_intersect_key($this->facts, $other->facts) as $variable => $left) {
            $joined = $left->join($other->typeOf($variable));

            if (!$joined->isUnknown()) {
                $facts[$variable] = $joined;
            }
        }

        return new self($facts);
    }

    public function equivalent(self $other): bool
    {
        if ($this->quarantined !== $other->quarantined || count($this->facts) !== count($other->facts)) {
            return false;
        }

        foreach ($this->facts as $variable => $type) {
            if (!$type->equivalent($other->typeOf($variable))) {
                return false;
            }
        }

        return true;
    }
}
