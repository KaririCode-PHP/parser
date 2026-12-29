<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Immutable must-alias and may-alias relations between named storage slots.
 *
 * Preconditions: initially independent slots, finite lexical variable names,
 * no unmodelled references or escapes. This does not track object identity.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\LocalAliasRelations;
 *
 * // $b =& $a;
 * $aliases = LocalAliasRelations::empty()->bind('$b', '$a');
 *
 * assert($aliases->mustAlias('$a', '$b'));
 * assert(in_array('$b', $aliases->affectedByWrite('$a'), true));
 * assert(!$aliases->detach('$b')->mayAlias('$a', '$b'));
 * ```
 *
 * References: forward may/must alias analysis and product lattices.
 *
 * @experimental
 */
final readonly class LocalAliasRelations
{
    /**
     * Relations contain unordered pairs of distinct local slot names.
     *
     * @param array<string, true> $must
     * @param array<string, true> $may
     */
    private function __construct(private array $must, private array $may) {}

    public static function empty(): self
    {
        return new self([], []);
    }

    public function mustAlias(string $left, string $right): bool
    {
        self::validate($left);
        self::validate($right);

        return $left === $right || isset($this->must[self::pair($left, $right)]);
    }

    public function mayAlias(string $left, string $right): bool
    {
        self::validate($left);
        self::validate($right);

        return $left === $right || isset($this->may[self::pair($left, $right)]);
    }

    /**
     * Reference assignment: detach target from its old group, then bind it
     * to the source slot and the source's possible and definite aliases.
     */
    public function bind(string $target, string $source): self
    {
        self::validate($target);
        self::validate($source);

        if ($target === $source) {
            return $this;
        }

        return new self(
            self::rebind(relation: $this->must, target: $target, source: $source),
            self::rebind(relation: $this->may, target: $target, source: $source),
        );
    }

    /** Unset detaches a name, not the other members of its reference group. */
    public function detach(string $variable): self
    {
        self::validate($variable);

        return new self(
            self::without($this->must, $variable),
            self::without($this->may, $variable),
        );
    }

    /** @return list<string> Names that a write to this slot may affect. */
    public function affectedByWrite(string $variable): array
    {
        self::validate($variable);

        return self::neighbors($this->may, $variable);
    }

    /** @return list<string> Names that a write to this slot definitely affects. */
    public function definiteWriteTargets(string $variable): array
    {
        self::validate($variable);

        return self::neighbors($this->must, $variable);
    }

    public function join(self $other): self
    {
        return new self(array_intersect_key($this->must, $other->must), $this->may + $other->may);
    }

    public function equivalent(self $other): bool
    {
        return self::samePairs($this->must, $other->must) && self::samePairs($this->may, $other->may);
    }

    public function pairCount(): int
    {
        return count($this->may);
    }

    /**
     * @param array<string, true> $left
     * @param array<string, true> $right
     */
    private static function samePairs(array $left, array $right): bool
    {
        return count($left) === count($right) && array_diff_key($left, $right) === [];
    }

    /**
     * @param array<string, true> $relation
     * @return array<string, true>
     */
    private static function rebind(array $relation, string $target, string $source): array
    {
        $relation = self::without($relation, $target);

        foreach (self::neighbors($relation, $source) as $alias) {
            $relation[self::pair($target, $alias)] = true;
        }

        return $relation;
    }

    /**
     * @param array<string, true> $relation
     * @return array<string, true>
     */
    private static function without(array $relation, string $variable): array
    {
        foreach (self::neighbors($relation, $variable) as $alias) {
            unset($relation[self::pair($variable, $alias)]);
        }

        return $relation;
    }

    /**
     * @param array<string, true> $relation
     * @return list<string>
     */
    private static function neighbors(array $relation, string $variable): array
    {
        $names = [$variable];

        foreach ($relation as $pair => $_present) {
            $parts = explode("\0", $pair);
            $left = $parts[0];
            $right = $parts[1] ?? '';

            if ($left === $variable) {
                $names[] = $right;
            } elseif ($right === $variable) {
                $names[] = $left;
            }
        }

        sort($names, SORT_STRING);

        return $names;
    }

    private static function pair(string $left, string $right): string
    {
        return strcmp($left, $right) <= 0 ? $left . "\0" . $right : $right . "\0" . $left;
    }

    private static function validate(string $variable): void
    {
        if (preg_match('/\A\$(?:[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*|:(?:heap|array):[0-9a-f]+)\z/', $variable) !== 1) {
            throw new \InvalidArgumentException('Alias relations require a named local variable slot');
        }
    }
}
