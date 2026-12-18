<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Node;

/**
 * A declared type as Zend stores it once compiled: the class names in
 * source order, an inner list being a bracketed intersection, and the mask
 * of the built-in types; `iterable` becomes `Traversable|array`, `mixed`
 * the whole mask, `self` and `parent` the names they stand for. Prints as
 * zend_type_to_string_resolved() does at compile time: the names, then
 * static, callable, object, array, string, int, float, bool (or false, or
 * true), void, never, and null as `?T` when one other type is left.
 *
 * Preconditions: names are resolved by the caller (fromNode() asks it);
 * parse() reads what toString() prints.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: TypeShape::parse('?DateTimeZone')->toString() — '?DateTimeZone'
 * References: Zend/zend_compile.c, zend_compile_typename(),
 * zend_type_to_string_resolved() (php-src 8.4–8.6).
 *
 * @internal
 */
final readonly class TypeShape
{
    public const int NULL = 1;

    public const int FALSE = 2;

    public const int TRUE = 4;

    public const int LONG = 8;

    public const int DOUBLE = 16;

    public const int STRING = 32;

    public const int ARRAY = 64;

    public const int OBJECT = 128;

    public const int RESOURCE = 256;

    public const int CALLABLE = 512;

    public const int VOID = 1024;

    public const int STATIC = 2048;

    public const int NEVER = 4096;

    public const int BOOL = self::FALSE | self::TRUE;

    /** MAY_BE_ANY: what `mixed` declares. */
    public const int ANY = self::NULL | self::BOOL | self::LONG | self::DOUBLE | self::STRING | self::ARRAY | self::OBJECT | self::RESOURCE;

    /** The built-in type names, lower case, with their bits. */
    private const array BUILTIN = [
        'null' => self::NULL, 'false' => self::FALSE, 'true' => self::TRUE, 'bool' => self::BOOL,
        'int' => self::LONG, 'float' => self::DOUBLE, 'string' => self::STRING, 'array' => self::ARRAY,
        'object' => self::OBJECT, 'callable' => self::CALLABLE, 'void' => self::VOID, 'static' => self::STATIC,
        'never' => self::NEVER, 'mixed' => self::ANY,
    ];

    /** The printing order of zend_type_to_string_resolved(), after the names. */
    private const array ORDER = [
        'static' => self::STATIC, 'callable' => self::CALLABLE, 'object' => self::OBJECT, 'array' => self::ARRAY,
        'string' => self::STRING, 'int' => self::LONG, 'float' => self::DOUBLE,
    ];

    /**
     * @param list<string|list<string>> $names the class names; with $intersection, the
     *                                         members of a pure intersection
     */
    public function __construct(
        public array $names,
        public int $mask,
        public bool $intersection = false,
    ) {}

    /**
     * The type $node declares, its class names resolved by $resolve
     * (`self` and `parent` included); null without a type.
     *
     * @param \Closure(string): string $resolve
     *
     * @return ($node is TypeNode ? self : ?self)
     */
    public static function fromNode(?Node $node, \Closure $resolve): ?self
    {
        if (!$node instanceof TypeNode) {
            return null;
        }

        if ($node->isIntersection()) {
            return new self(names: self::members(node: $node, resolve: $resolve), mask: 0, intersection: true);
        }

        $names = [];
        $mask  = $node->isNullable() ? self::NULL : 0;

        foreach ($node->isUnion() ? $node->parts() : [$node] as $part) {
            [$name, $bits] = self::part(part: $part, resolve: $resolve);
            $mask |= $bits;

            if ($name !== null) {
                $names[] = $name;
            }
        }

        return new self(names: $names, mask: $mask);
    }

    /**
     * One member of a union: its class name or bracketed intersection,
     * and its built-in bits; `iterable` is both.
     *
     * @param \Closure(string): string $resolve
     *
     * @return array{string|list<string>|null, int}
     */
    private static function part(Node $part, \Closure $resolve): array
    {
        if (!$part instanceof TypeNode) {
            return [null, 0];
        }

        if ($part->isIntersection()) {
            return [self::members(node: $part, resolve: $resolve), 0];
        }

        $name = strtolower(ltrim($part->name(), '\\'));

        return match (true) {
            isset(self::BUILTIN[$name]) => [null, self::BUILTIN[$name]],
            $name === 'iterable'        => ['Traversable', self::ARRAY],
            default                     => [$resolve($part->name()), 0],
        };
    }

    /** The type toString() printed. */
    public static function parse(string $type): self
    {
        if (str_starts_with($type, '?')) {
            $inner = self::parse(substr($type, 1));

            return new self(names: $inner->names, mask: $inner->mask | self::NULL);
        }

        if (!str_contains($type, '|') && str_contains($type, '&')) {
            return new self(names: explode('&', $type), mask: 0, intersection: true);
        }

        $names = [];
        $mask  = 0;

        foreach (explode('|', $type) as $part) {
            $bits = self::BUILTIN[$part] ?? null;

            if ($bits !== null) {
                $mask |= $bits;
            } elseif (str_starts_with($part, '(')) {
                $names[] = explode('&', substr(string: $part, offset: 1, length: -1));
            } else {
                $names[] = $part;
            }
        }

        return new self(names: $names, mask: $mask);
    }

    /** As zend_type_to_string_resolved() prints it while Zend compiles. */
    public function toString(): string
    {
        if ($this->intersection) {
            /** @var list<string> $members an intersection holds only names, and neither analyser ties $names to $intersection (E-077). */
            $members = $this->names;

            return implode('&', $members);
        }

        $parts = [];

        foreach ($this->names as $name) {
            $parts[] = \is_array($name) ? '(' . implode('&', $name) . ')' : $name;
        }

        if ($this->mask === self::ANY) {
            $parts[] = 'mixed';

            return implode('|', $parts);
        }

        foreach (self::ORDER as $keyword => $bit) {
            if (($this->mask & $bit) !== 0) {
                $parts[] = $keyword;
            }
        }

        $parts = [...$parts, ...self::booleanAndBottom($this->mask)];

        if (($this->mask & self::NULL) === 0) {
            return implode('|', $parts);
        }

        return \count($parts) === 1 && !str_contains($parts[0], '&') ? '?' . $parts[0] : implode('|', [...$parts, 'null']);
    }

    /** Whether the type declares $bits (any of them). */
    public function allows(int $bits): bool
    {
        return ($this->mask & $bits) !== 0;
    }

    /**
     * The member names of an intersection, resolved.
     *
     * @param \Closure(string): string $resolve
     *
     * @return list<string>
     */
    private static function members(TypeNode $node, \Closure $resolve): array
    {
        $names = [];

        foreach ($node->parts() as $part) {
            $names[] = $resolve($part instanceof TypeNode ? $part->name() : '');
        }

        return $names;
    }

    /** @return list<string> bool, false or true; then void and never */
    private static function booleanAndBottom(int $mask): array
    {
        $parts = match (true) {
            ($mask & self::BOOL) === self::BOOL => ['bool'],
            ($mask & self::FALSE) !== 0         => ['false'],
            ($mask & self::TRUE) !== 0          => ['true'],
            default                             => [],
        };

        foreach (['void' => self::VOID, 'never' => self::NEVER] as $keyword => $bit) {
            if (($mask & $bit) !== 0) {
                $parts[] = $keyword;
            }
        }

        return $parts;
    }
}
