<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\ValueObject\Span;

/**
 * One class-like as Zend's compile-time linking sees it: its name, kind
 * and modifiers, its parent and interfaces by name, and its function
 * table, properties and constants, own members first and inherited ones
 * after them in the order Zend appends them. A class Zend has linked also
 * knows its parent and every interface it implements.
 *
 * Preconditions: tables are keyed by lower-case method names and by the
 * case-sensitive names of properties and constants.
 * Thread-safety: not thread-safe; linking fills the tables once.
 * Side effects: none.
 * Example: $class->is(ClassShape::FINAL)
 * References: Zend/zend_compile.h, zend_class_entry (php-src 8.4–8.6).
 *
 * @internal
 */
final class ClassShape
{
    public const int INTERFACE = 1;

    public const int TRAIT = 2;

    public const int ENUM = 4;

    public const int FINAL = 8;

    public const int ABSTRACT = 16;

    public const int READ_ONLY = 32;

    public const int ANONYMOUS = 64;

    /** @var array<string, MethodShape> lower-case name → method */
    public array $methods = [];

    /** @var array<string, MemberShape> */
    public array $properties = [];

    /** @var array<string, MemberShape> */
    public array $constants = [];

    /** The parent once linked. */
    public ?ClassShape $parent = null;

    /** @var array<string, self> lower-case name → every interface implemented, once linked */
    public array $interfaces = [];

    /** @var array<string, true> the properties that override one of the parent's, once linked */
    public array $overriddenProperties = [];

    /** Where a user class is declared, for the diagnostics. */
    public ?Span $span = null;

    /** Reads the tables of a user class, once, when a check needs them. */
    public ?\Closure $pending = null;

    /**
     * The first method and the first property (promoted ones included)
     * with `#[\Override]`, each with where it is declared and, for a
     * property, whether it is promoted; then the first `#[\Override]` of
     * a property that zend_inheritance_check_override() reaches, in
     * declaration order: the property's own (PHP 8.5), else its get hook,
     * else its set hook, with whether it is a hook's (its name is then
     * `$p::get` or `$p::set`).
     *
     * @var array{?array{string, ?Span}, ?array{string, ?Span, bool}, ?array{string, ?Span, bool}}
     */
    public array $overrides = [null, null, null];

    /** A member is abstract: zend_verify_abstract_class() needs the tables. */
    public bool $abstract = false;

    /**
     * @param list<string> $interfaceNames the interfaces the declaration names
     */
    public function __construct(
        public readonly string $name,
        public readonly int $flags,
        public readonly ?string $parentName,
        public readonly array $interfaceNames,
    ) {}

    /** The class with its tables read. */
    public function complete(): self
    {
        $pending       = $this->pending;
        $this->pending = null;

        if ($pending !== null) {
            $pending();
        }

        return $this;
    }

    /**
     * Drops what the class refers to once its tree is linked: its members
     * refer back to it, and the cycles would otherwise wait for PHP's
     * cycle collector.
     */
    public function release(): void
    {
        $this->methods    = [];
        $this->properties = [];
        $this->constants  = [];
        $this->interfaces = [];
        $this->parent     = null;
        $this->pending    = null;
    }

    public function is(int $flag): bool
    {
        return ($this->flags & $flag) !== 0;
    }

    public function key(): string
    {
        return strtolower($this->name);
    }

    /**
     * Whether this class is $other or extends or implements it, as
     * unlinked_instanceof() answers: through the parent and the
     * interfaces this class knows.
     */
    public function isSubtypeOf(self $other): bool
    {
        if (!$other->is(self::INTERFACE)) {
            for ($current = $this; $current !== null; $current = $current->parent) {
                if ($current === $other) {
                    return true;
                }
            }

            return false;
        }

        $key = $other->key();

        for ($current = $this; $current !== null; $current = $current->parent) {
            if ($current === $other || isset($current->interfaces[$key])) {
                return true;
            }
        }

        return false;
    }

    /** What zend_get_object_type_uc() calls it. */
    public function kind(): string
    {
        return match (true) {
            $this->is(self::INTERFACE) => 'Interface',
            $this->is(self::TRAIT)     => 'Trait',
            $this->is(self::ENUM)      => 'Enum',
            default                    => 'Class',
        };
    }
}
