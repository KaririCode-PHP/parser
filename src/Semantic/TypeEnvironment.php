<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

/**
 * Sparse immutable map of local variables to abstract value types.
 *
 * Preconditions: one lexical scope; absence denotes unknown, not undefined.
 * An impossible state is represented by null outside this environment.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: TypeEnvironment::empty()->assign('$x', $type).
 * References: pointwise product lattices and forward data-flow analysis.
 */
final readonly class TypeEnvironment
{
    /** @param array<string, AbstractType> $facts */
    private function __construct(private array $facts) {}

    public static function empty(): self
    {
        return new self([]);
    }

    public function typeOf(string $variable): AbstractType
    {
        return $this->facts[$variable] ?? AbstractType::unknown();
    }

    public function assign(string $variable, AbstractType $type): self
    {
        if (!str_starts_with($variable, '
            throw new \InvalidArgumentException('An impossible type cannot be assigned to a reachable environment');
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
        $type = $this->typeOf($variable)->meet($constraint);

        return $type->isBottom() ? null : $this->assign($variable, $type);
    }

    public function join(self $other): self
    {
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
        if (count($this->facts) !== count($other->facts)) {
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
) || $variable === '
            throw new \InvalidArgumentException('An impossible type cannot be assigned to a reachable environment');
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
        $type = $this->typeOf($variable)->meet($constraint);

        return $type->isBottom() ? null : $this->assign($variable, $type);
    }

    public function join(self $other): self
    {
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
        if (count($this->facts) !== count($other->facts)) {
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
) {
            throw new \InvalidArgumentException('A local variable name must include its dollar prefix');
        }

        if ($type->isBottom()) {
            throw new \InvalidArgumentException('An impossible type cannot be assigned to a reachable environment');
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
        $type = $this->typeOf($variable)->meet($constraint);

        return $type->isBottom() ? null : $this->assign($variable, $type);
    }

    public function join(self $other): self
    {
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
        if (count($this->facts) !== count($other->facts)) {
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
