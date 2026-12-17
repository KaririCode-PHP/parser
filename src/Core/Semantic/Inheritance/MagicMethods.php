<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Enum\PhpVersion;

/**
 * The signature Zend requires of a magic method, checked once it has
 * compiled the method: how many parameters, none by reference, static or
 * not, the types a parameter and the return type may declare, no return
 * type on a constructor or destructor, and from PHP 8.5 no
 * `#[\NoDiscard]` on one that returns nothing. A magic method that is not
 * public only warns, which `php -l` does not reject.
 *
 * Preconditions: $scope resolves the names of the method's attributes.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: MagicMethods::error(method: $node, class: $class, context: [$scope, PhpVersion::Php86])
 * References: ADR-018; Zend/zend_API.c, zend_check_magic_method_implementation()
 * (php-src 8.4–8.6).
 *
 * @internal
 */
final class MagicMethods
{
    /** Must be static. */
    private const int STATIC = 1;

    /** Cannot be static. */
    private const int INSTANCE = 2;

    /** No return type at all. */
    private const int NONE = -1;

    /**
     * Lower-case name → the number of parameters (null: any), static or
     * not, the type each leading parameter must accept, the return type
     * (0: any, NONE: none).
     *
     * @var array<string, array{?int, int, list<int>, int}>
     */
    private const array RULES = [
        '__construct'   => [null, self::INSTANCE, [], self::NONE],
        '__destruct'    => [0, self::INSTANCE, [], self::NONE],
        '__clone'       => [0, self::INSTANCE, [], TypeShape::VOID],
        '__get'         => [1, self::INSTANCE, [TypeShape::STRING], 0],
        '__set'         => [2, self::INSTANCE, [TypeShape::STRING], TypeShape::VOID],
        '__unset'       => [1, self::INSTANCE, [TypeShape::STRING], TypeShape::VOID],
        '__isset'       => [1, self::INSTANCE, [TypeShape::STRING], TypeShape::BOOL],
        '__call'        => [2, self::INSTANCE, [TypeShape::STRING, TypeShape::ARRAY], 0],
        '__callstatic'  => [2, self::STATIC, [TypeShape::STRING, TypeShape::ARRAY], 0],
        '__tostring'    => [0, self::INSTANCE, [], TypeShape::STRING],
        '__debuginfo'   => [0, self::INSTANCE, [], TypeShape::ARRAY | TypeShape::NULL],
        '__serialize'   => [0, self::INSTANCE, [], TypeShape::ARRAY],
        '__unserialize' => [1, self::INSTANCE, [TypeShape::ARRAY], TypeShape::VOID],
        '__set_state'   => [1, self::STATIC, [TypeShape::ARRAY], TypeShape::OBJECT],
        '__invoke'      => [null, self::INSTANCE, [], 0],
        '__sleep'       => [0, self::INSTANCE, [], TypeShape::ARRAY],
        '__wakeup'      => [0, self::INSTANCE, [], TypeShape::VOID],
    ];

    private function __construct() {}

    /**
     * The first error Zend reports on the signature of $method, or null.
     *
     * @param array{NameScope, PhpVersion} $context
     */
    public static function error(MethodNode $method, ClassShape $class, array $context): ?string
    {
        $rule = str_starts_with($method->name(), '__') ? self::RULES[strtolower($method->name())] ?? null : null;

        if ($rule === null) {
            return null;
        }

        [$count, $static, $types, $return] = $rule;
        $where                              = Declaration::scope($class) . '::' . $method->name();

        return self::countError(method: $method, count: $count, where: $where)
            ?? self::staticError(method: $method, static: $static, where: $where)
            ?? self::typeError(method: $method, types: $types, where: $where)
            ?? self::returnError(method: $method, return: $return, context: [$where, ...$context]);
    }

    /** zend_check_magic_method_args(). */
    private static function countError(MethodNode $method, ?int $count, string $where): ?string
    {
        if ($count === null) {
            return null;
        }

        $params = array_values(array_filter($method->params(), static fn(ParamNode $param): bool => !$param->isVariadic()));

        if (\count($params) !== $count) {
            return match ($count) {
                0       => "Method {$where}() cannot take arguments",
                1       => "Method {$where}() must take exactly 1 argument",
                default => "Method {$where}() must take exactly {$count} arguments",
            };
        }

        foreach ($params as $param) {
            if ($param->isByRef()) {
                return "Method {$where}() cannot take arguments by reference";
            }
        }

        return null;
    }

    private static function staticError(MethodNode $method, int $static, string $where): ?string
    {
        return match (true) {
            $static === self::INSTANCE && $method->isStatic() => "Method {$where}() cannot be static",
            $static === self::STATIC && !$method->isStatic()  => "Method {$where}() must be static",
            default                                           => null,
        };
    }

    /**
     * zend_check_magic_method_arg_type(): a declared type must accept the
     * one Zend passes.
     *
     * @param list<int> $types
     */
    private static function typeError(MethodNode $method, array $types, string $where): ?string
    {
        foreach ($types as $i => $bit) {
            $param = $method->params()[$i];
            $type  = TypeShape::fromNode(node: $param->type(), resolve: static fn(string $name): string => $name);

            if ($type !== null && ($type->mask & $bit) === 0) {
                return "{$where}(): Parameter #" . ($i + 1) . " (\${$param->name()}) must be of type " . (new TypeShape(names: [], mask: $bit))->toString() . ' when declared';
            }
        }

        return null;
    }

    /**
     * zend_check_magic_method_return_type() and _no_return_type(), with
     * the `#[\NoDiscard]` rule of PHP 8.5 for those that return nothing.
     *
     * @param array{string, NameScope, PhpVersion} $context
     */
    private static function returnError(MethodNode $method, int $return, array $context): ?string
    {
        [$where, $scope, $version] = $context;
        $noDiscard                 = $version !== PhpVersion::Php84 && self::noDiscard(method: $method, scope: $scope)
            ? "Method {$where} cannot be #[\\NoDiscard]"
            : null;
        $type                      = TypeShape::fromNode(node: $method->returnType(), resolve: static fn(string $name): string => $name);

        return match (true) {
            $return === self::NONE => $type !== null ? "Method {$where}() cannot declare a return type" : $noDiscard,
            $return === TypeShape::VOID && $noDiscard !== null => $noDiscard,
            $type === null || $return === 0 || self::returns(type: $type, return: $return) => null,
            default => "{$where}(): Return type must be " . (new TypeShape(names: [], mask: $return))->toString() . ' when declared',
        };
    }

    /** Whether the declared $type fits $return: never always does; static and classes only object. */
    private static function returns(TypeShape $type, int $return): bool
    {
        $extra   = $type->mask & ~$return;
        $complex = $type->names !== [] || ($extra & TypeShape::STATIC) !== 0;
        $extra  &= ~TypeShape::STATIC;

        return ($type->mask & TypeShape::NEVER) !== 0 || ($extra === 0 && (!$complex || $return === TypeShape::OBJECT));
    }

    private static function noDiscard(MethodNode $method, NameScope $scope): bool
    {
        foreach ($method->attributeGroups() as $group) {
            foreach ($group->attributes() as $attribute) {
                if (strtolower($scope->className($attribute->name())) === 'nodiscard') {
                    return true;
                }
            }
        }

        return false;
    }
}
