<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\Enum\PhpVersion;

/**
 * Prints a method as Zend's inheritance messages show it:
 * `& Scope::name(Type &...$param = default): Return`, the `& ` only for a
 * method that returns by reference (`&` from PHP 8.6), a default only for
 * the parameters after the last required one, `<default>` for an internal
 * one that declares none.
 *
 * Preconditions: the defaults of user parameters are already printed as
 * Zend prints them (DefaultValue).
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: Declaration::of($method, PhpVersion::Php86) — 'DateTimeZone::listIdentifiers(int $timezoneGroup = DateTimeZone::ALL, ?string $countryCode = null): array'
 * References: Zend/zend_inheritance.c, zend_get_function_declaration(),
 * zend_append_type_hint() (php-src 8.4–8.6).
 *
 * @internal
 */
final class Declaration
{
    private function __construct() {}

    public static function of(MethodShape $method, PhpVersion $version): string
    {
        $params = [];

        foreach ($method->params as $i => $param) {
            $text = ($param->type === null ? '' : $param->type->toString() . ' ')
                . ($param->mode === ParamShape::BY_VALUE ? '' : '&')
                . ($param->variadic ? '...' : '')
                . '$' . $param->name;

            if ($i >= $method->required && !$param->variadic) {
                $text .= ' = ' . $param->printedDefault();
            }

            $params[] = $text;
        }

        $reference = $version === PhpVersion::Php86 ? '&' : '& ';

        return ($method->is(MethodShape::RETURNS_REFERENCE) ? $reference : '')
            . self::scope($method->scope) . '::' . $method->name
            . '(' . implode(', ', $params) . ')'
            . ($method->returnType === null ? '' : ': ' . $method->returnType->toString());
    }

    /**
     * The name zend_generate_anon_class_name() gives an anonymous class
     * in messages: its parent's name, else its first interface's, else
     * `class`, as the source resolves it, then `@anonymous`.
     */
    public static function anonymous(?string $parent, ?string $interface): string
    {
        return ($parent ?? $interface ?? 'class') . '@anonymous';
    }

    /** The name of a class as Zend prints it: an anonymous class's up to its NUL byte. */
    public static function scope(ClassShape $class): string
    {
        $end = strpos($class->name, "\0");

        return $end === false ? $class->name : substr(string: $class->name, offset: 0, length: $end);
    }
}
