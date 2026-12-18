<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\ValueObject\Span;

/**
 * One method of a class as Zend's inheritance checks see it: the class
 * that declares it (the scope, which inherited copies keep), its flags,
 * parameters, required count and return type, whether that return type is
 * tentative, and the prototype it overrides, which decides whether a
 * constructor is checked at all.
 *
 * Preconditions: $required counts the parameters before the last required
 * one, as Zend's required_num_args; a variadic parameter comes last.
 * Thread-safety: immutable; withPrototype() returns a copy.
 * Side effects: none.
 * Example: $method->is(MethodShape::FINAL)
 * References: Zend/zend_compile.h, zend_op_array and zend_internal_function
 * (php-src 8.4–8.6).
 *
 * @internal
 */
final readonly class MethodShape
{
    public const int STATIC = 1;

    public const int FINAL = 2;

    public const int ABSTRACT = 4;

    public const int PRIVATE = 8;

    public const int PROTECTED = 16;

    public const int RETURNS_REFERENCE = 32;

    /** `#[\Override]`, on user methods. */
    public const int OVERRIDE = 64;

    /** `#[\ReturnTypeWillChange]`, on user methods. */
    public const int RETURN_TYPE_WILL_CHANGE = 128;

    /** @param list<ParamShape> $params */
    public function __construct(
        public string $name,
        public ClassShape $scope,
        public int $flags,
        public array $params,
        public int $required,
        public ?TypeShape $returnType,
        public bool $tentative = false,
        public ?Span $span = null,
        public ?MethodShape $prototype = null,
    ) {}

    public function is(int $flag): bool
    {
        return ($this->flags & $flag) !== 0;
    }

    public function isConstructor(): bool
    {
        return strtolower($this->name) === '__construct';
    }

    public function isVariadic(): bool
    {
        $last = array_key_last($this->params);

        return $last !== null && $this->params[$last]->variadic;
    }

    /** ZEND_ACC_PUBLIC 1, ZEND_ACC_PROTECTED 2, ZEND_ACC_PRIVATE 4: a wider rank is more restrictive. */
    public function visibilityRank(): int
    {
        return self::rankOf($this->flags);
    }

    /** What zend_visibility_string() calls the visibility. */
    public function visibility(): string
    {
        return self::nameOf($this->visibilityRank());
    }

    /** The visibility rank of member flags. */
    public static function rankOf(int $flags): int
    {
        return match (true) {
            ($flags & self::PRIVATE) !== 0   => 4,
            ($flags & self::PROTECTED) !== 0 => 2,
            default                          => 1,
        };
    }

    /** The flag of $visibility; public has none (ZEND_ACC_PUBLIC). */
    public static function ofVisibility(Visibility $visibility): int
    {
        return match ($visibility) {
            Visibility::Private   => self::PRIVATE,
            Visibility::Protected => self::PROTECTED,
            Visibility::Public    => 0,
        };
    }

    /** What zend_visibility_string() calls a visibility rank. */
    public static function nameOf(int $rank): string
    {
        return match ($rank) {
            4       => 'private',
            2       => 'protected',
            default => 'public',
        };
    }

    /**
     * The prototype a method overriding this one gets, as
     * do_inheritance_check_on_method() sets it: none when this method is
     * private and not abstract, or a constructor whose prototype is not
     * abstract; else this method's own prototype, or this method.
     */
    public function overridePrototype(): ?self
    {
        if (($this->flags & (self::PRIVATE | self::ABSTRACT)) === self::PRIVATE) {
            return null;
        }

        $prototype = $this->prototype ?? $this;

        return $this->isConstructor() && !$prototype->is(self::ABSTRACT) ? null : $prototype;
    }

    public function withPrototype(self $prototype): self
    {
        return new self(
            name: $this->name,
            scope: $this->scope,
            flags: $this->flags,
            params: $this->params,
            required: $this->required,
            returnType: $this->returnType,
            tentative: $this->tentative,
            span: $this->span,
            prototype: $prototype,
        );
    }
}
