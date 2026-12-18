<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\ValueObject\Span;

/**
 * One property or class constant of a class as Zend's inheritance checks
 * see it: the class that declares it, its flags and its type. A property
 * notes its set visibility, whether it is virtual and which hooks it
 * declares, which decide how its type is checked against the inherited
 * one; `#[\Override]` marks a property that must override one. Its hooks
 * are the methods Zend compiles them into.
 *
 * Preconditions: the flags are the MethodShape visibility, STATIC, FINAL
 * and ABSTRACT bits plus the ones below.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: $member->is(MemberShape::READ_ONLY)
 * References: Zend/zend_inheritance.c, prop_get_variance(),
 * do_inherit_property(), do_inherit_constant_check(); Zend/zend_API.c,
 * zend_declare_typed_property() (php-src 8.4–8.6).
 *
 * @internal
 */
final readonly class MemberShape
{
    public const int READ_ONLY = 64;

    /** `#[\Override]`, on user properties. */
    public const int OVERRIDE = 128;

    /** A property without a backing value: its hooks do not use it. */
    public const int VIRTUAL = 256;

    public const int GET_HOOK = 512;

    public const int SET_HOOK = 1024;

    public const int PRIVATE_SET = 2048;

    public const int PROTECTED_SET = 4096;

    /** A property declared with a default value. */
    public const int DEFAULT = 8192;

    /** A property with an abstract hook. */
    public const int ABSTRACT_HOOK = 16384;

    /** A property whose get hook returns by reference (`&get`). */
    public const int GET_BY_REFERENCE = 32768;

    /**
     * @param array<string, MethodShape> $hooks 'get' and 'set' as Zend compiles them:
     *                                          `$name::get(): Type`, `$name::set(Type $value): void`
     */
    public function __construct(
        public string $name,
        public ClassShape $scope,
        public int $flags,
        public ?TypeShape $type,
        public ?Span $span = null,
        public array $hooks = [],
    ) {}

    public function is(int $flag): bool
    {
        return ($this->flags & $flag) !== 0;
    }

    /** ZEND_ACC_PUBLIC 1, ZEND_ACC_PROTECTED 2, ZEND_ACC_PRIVATE 4. */
    public function visibilityRank(): int
    {
        return MethodShape::rankOf($this->flags);
    }

    /**
     * The set visibility Zend stores: an explicit stricter one, or
     * protected(set) for a public readonly property; 0 for none (the
     * property's own visibility applies).
     */
    public function writeRank(): int
    {
        return match (true) {
            $this->is(self::PRIVATE_SET)                                 => 4,
            $this->is(self::PROTECTED_SET)                               => 2,
            $this->is(self::READ_ONLY) && $this->visibilityRank() === 1 => 2,
            default                                                      => 0,
        };
    }

    /**
     * The variance Zend checks the type of a property with: a virtual
     * property with only a get hook may narrow it (1), with only a set
     * hook widen it (-1); any other keeps it (0).
     */
    public function variance(): int
    {
        if (!$this->is(self::VIRTUAL) || !$this->is(self::GET_HOOK | self::SET_HOOK)) {
            return 0;
        }

        return match (true) {
            !$this->is(self::SET_HOOK) => 1,
            !$this->is(self::GET_HOOK) => -1,
            default                    => 0,
        };
    }

    /**
     * property_has_operation(): whether the property can be read
     * ($set false) or written ($set true) without a hook of that kind.
     */
    public function hasOperation(bool $set): bool
    {
        $hook = $set ? self::SET_HOOK : self::GET_HOOK;

        return (!$this->is(self::VIRTUAL) && (!$set || !$this->is(self::READ_ONLY))) || $this->is($hook);
    }
}
