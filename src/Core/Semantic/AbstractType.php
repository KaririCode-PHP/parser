<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Enum\AbstractTypeKind;

/**
 * Immutable union of disjoint PHP value categories and exact runtime classes.
 * exactObject() stores the class name in lower case and without its leading
 * backslash; exactClass() and exactClasses() return that form.
 *
 * Preconditions: exact class names are resolved, not source aliases.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $id = AbstractType::of(AbstractTypeKind::Integer, AbstractTypeKind::Null_);
 * assert($id->contains(AbstractTypeKind::Null_));
 * assert(AbstractType::of(AbstractTypeKind::Integer)->isSubtypeOf($id));
 *
 * $service = AbstractType::exactObject('App\Service\Checkout');
 * assert($service->exactClass() === 'app\service\checkout');   // PHP names ignore case
 * ```
 *
 * References: powerset lattices and abstract interpretation.
 *
 * @experimental
 */
final readonly class AbstractType
{
    private const int ALL = 511;

    /**
     * Null classes means unrestricted objects when the object bit is present.
     * Otherwise classes is a sorted, nonempty set of exact runtime classes.
     *
     * @param list<string>|null $classes
     */
    private function __construct(private int $mask, private ?array $classes = null) {}

    public static function bottom(): self
    {
        return new self(0);
    }

    public static function unknown(): self
    {
        return new self(self::ALL);
    }

    public static function of(AbstractTypeKind ...$kinds): self
    {
        $mask = 0;

        foreach ($kinds as $kind) {
            $mask |= $kind->bit();
        }

        return new self($mask);
    }

    public static function exactObject(string $class): self
    {
        $name = strtolower(ltrim($class, '\\'));

        if ($name === '') {
            throw new \InvalidArgumentException('An exact class name must not be empty');
        }

        return new self(AbstractTypeKind::Object_->bit(), [$name]);
    }

    public function contains(AbstractTypeKind $kind): bool
    {
        return ($this->mask & $kind->bit()) !== 0;
    }

    public function isBottom(): bool
    {
        return $this->mask === 0;
    }

    public function isUnknown(): bool
    {
        return $this->mask === self::ALL && $this->classes === null;
    }

    /** @return list<string>|null */
    public function exactClasses(): ?array
    {
        return $this->classes;
    }

    public function exactClass(): ?string
    {
        if ($this->mask !== AbstractTypeKind::Object_->bit() || $this->classes === null) {
            return null;
        }

        return count($this->classes) === 1 ? $this->classes[0] : null;
    }

    public function join(self $other): self
    {
        $mask = $this->mask | $other->mask;

        if ($this->unrestrictedObjects() || $other->unrestrictedObjects()) {
            return new self($mask);
        }

        $classes = array_values(array_unique([...($this->classes ?? []), ...($other->classes ?? [])]));
        sort($classes, SORT_STRING);

        return new self($mask, $classes === [] ? null : $classes);
    }

    public function meet(self $other): self
    {
        $mask = $this->mask & $other->mask;
        $object = AbstractTypeKind::Object_->bit();

        if (($mask & $object) === 0) {
            return new self($mask);
        }

        if ($this->classes === null || $other->classes === null) {
            return new self($mask, $this->classes ?? $other->classes);
        }

        $classes = array_values(array_intersect($this->classes, $other->classes));

        return $classes === [] ? new self($mask & ~$object) : new self($mask, $classes);
    }

    public function equivalent(self $other): bool
    {
        return $this->mask === $other->mask && $this->classes === $other->classes;
    }

    public function isSubtypeOf(self $other): bool
    {
        return $this->meet($other)->equivalent($this);
    }

    private function unrestrictedObjects(): bool
    {
        return $this->contains(AbstractTypeKind::Object_) && $this->classes === null;
    }
}
