<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\Visibility;

/**
 * The checks Zend makes on each method as it adds it to its class, before
 * any linking: where `abstract` may appear (from PHP 8.5 only in an
 * abstract class or a trait), what an interface method may declare, that
 * an abstract method has no body and a concrete one has one, and that a
 * class declares a method once.
 *
 * Preconditions: none.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: MethodDeclarations::error(method: $node, class: $class, context: [PhpVersion::Php86, false])
 * References: Zend/zend_compile.c, zend_begin_method_decl() (php-src 8.4–8.6).
 *
 * @internal
 */
final class MethodDeclarations
{
    private function __construct() {}

    /**
     * Zend's message on $method in $class, or null.
     *
     * @param array{PhpVersion, bool} $context the target, and whether the class already declares a method of that name
     */
    public static function error(MethodNode $method, ClassShape $class, array $context): ?string
    {
        [$version, $declared] = $context;

        if (self::passes(method: $method, class: $class, declared: $declared)) {
            return null;
        }

        $where = Declaration::scope($class) . '::' . $method->name() . '()';
        $error = $version === PhpVersion::Php84
            ? self::interfaceError(method: $method, class: $class, where: $where, abstract: true)
            : self::abstractError(method: $method, class: $class, where: $where) ?? self::interfaceError(method: $method, class: $class, where: $where, abstract: false);

        return $error ?? self::bodyError(method: $method, class: $class, where: $where)
            ?? ($declared ? "Cannot redeclare {$where}" : null);
    }

    /**
     * Whether $method passes every check, the common case, decided without
     * the text the checks report.
     */
    private static function passes(MethodNode $method, ClassShape $class, bool $declared): bool
    {
        if ($declared || $class->is(ClassShape::INTERFACE) || ($method->body() === null) !== $method->isAbstract()) {
            return false;
        }

        return !$method->isAbstract() || ($class->is(ClassShape::ABSTRACT | ClassShape::TRAIT) && ($method->visibility() !== Visibility::Private || $class->is(ClassShape::TRAIT)));
    }

    /** PHP 8.5: `abstract` outside an abstract class or a trait. */
    private static function abstractError(MethodNode $method, ClassShape $class, string $where): ?string
    {
        if (!$method->isAbstract() || $class->is(ClassShape::ABSTRACT | ClassShape::TRAIT)) {
            return null;
        }

        return match (true) {
            $class->is(ClassShape::ANONYMOUS)                     => "Anonymous class method {$method->name()}() must not be abstract",
            $class->is(ClassShape::ENUM | ClassShape::INTERFACE)  => $class->kind() . " method {$where} must not be abstract",
            default                                               => 'Class ' . Declaration::scope($class) . " declares abstract method {$method->name()}() and must therefore be declared abstract",
        };
    }

    /** An interface method: public, not final, and before PHP 8.5 not `abstract` either. */
    private static function interfaceError(MethodNode $method, ClassShape $class, string $where, bool $abstract): ?string
    {
        if (!$class->is(ClassShape::INTERFACE)) {
            return null;
        }

        return match (true) {
            $method->visibility() !== Visibility::Public => "Access type for interface method {$where} must be public",
            $method->isFinal()                          => "Interface method {$where} must not be final",
            $abstract && $method->isAbstract()          => "Interface method {$where} must not be abstract",
            default                                     => null,
        };
    }

    /** An abstract method neither private (but in a trait) nor with a body; a concrete one with a body. */
    private static function bodyError(MethodNode $method, ClassShape $class, string $where): ?string
    {
        $interface = $class->is(ClassShape::INTERFACE);

        if (!$method->isAbstract() && !$interface) {
            return $method->body() === null ? "Non-abstract method {$where} must contain body" : null;
        }

        $kind = $interface ? 'Interface' : 'Abstract';

        return match (true) {
            $method->visibility() === Visibility::Private && !$class->is(ClassShape::TRAIT) => "{$kind} function {$where} cannot be declared private",
            $method->body() !== null                                                        => "{$kind} function {$where} cannot contain body",
            default                                                                         => null,
        };
    }
}
