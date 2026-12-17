<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;

/**
 * A declared type as Zend's messages print it (zend_type_to_string()): the
 * classes in the order written, with `iterable` as `Traversable|array`
 * since PHP 8.2, then the built-in types in Zend's order, and null last:
 * a `?` before a single other type, `|null` after several. Class names are
 * printed as written, without a leading `\`.
 *
 * Preconditions: the type comes from PhpParser.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: ZendTypeString::of($type) is `string|int` for `int|string`.
 * References: zend_compile.c, zend_type_to_string_resolved() (php-src 8.4–8.6).
 *
 * @internal
 */
final class ZendTypeString
{
    /** Zend's order of the built-in types, by lower-case name; `iterable` adds its array there. */
    private const array BUILTINS = [
        'static' => 0, 'callable' => 1, 'object' => 2, 'array' => 3, 'iterable' => 3, 'string' => 4, 'int' => 5,
        'float' => 6, 'bool' => 7, 'false' => 8, 'true' => 9, 'void' => 10, 'never' => 11, 'mixed' => 12,
    ];

    private function __construct() {}

    public static function of(Decl\TypeNode $type): string
    {
        $classes  = [];
        $builtins = [];
        $nullable = $type->isNullable();

        foreach ($type->isUnion() ? $type->parts() : [$type] as $part) {
            if (!$part instanceof Decl\TypeNode) {
                continue;
            }

            $lower = \strtolower($part->name());

            if ($part->isIntersection()) {
                $classes[] = $type->isUnion() ? '(' . self::intersection($part) . ')' : self::intersection($part);
            } elseif ($lower === 'null') {
                $nullable = true;
            } elseif (isset(self::BUILTINS[$lower])) {
                $builtins[self::BUILTINS[$lower]] = $lower === 'iterable' ? 'array' : $lower;
                // An iterable is Traversable|array (zend_compile_single_typename()).
                if ($lower === 'iterable') {
                    $classes[] = 'Traversable';
                }
            } else {
                $classes[] = \ltrim($part->name(), '\\');
            }
        }

        \ksort($builtins);

        return self::withNull(\implode('|', [...$classes, ...$builtins]), $nullable);
    }

    private static function intersection(Decl\TypeNode $type): string
    {
        $names = [];

        foreach ($type->parts() as $part) {
            if ($part instanceof Decl\TypeNode) {
                $names[] = \ltrim($part->name(), '\\');
            }
        }

        return \implode('&', $names);
    }

    /** `?T` for a single type, `T|U|null` for several, as Zend appends null. */
    private static function withNull(string $type, bool $nullable): string
    {
        if (!$nullable) {
            return $type;
        }

        return \str_contains($type, '|') || \str_contains($type, '&') ? $type . '|null' : '?' . $type;
    }
}
