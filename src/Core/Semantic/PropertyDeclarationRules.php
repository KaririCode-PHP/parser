<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Decl\PropertyHookNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Semantic\Inheritance\MethodShape;
use KaririCode\Parser\Core\Semantic\Inheritance\PropertyDeclarations;
use KaririCode\Parser\ValueObject\Span;

/**
 * What Zend checks as it declares a property, in a class or promoted by a
 * constructor, in Zend's order, which PhpTypeChecker follows hook by hook
 * around the bodies it walks. zend_declare_typed_property(): a set
 * visibility needs a type and may not be wider than the visibility. Then
 * zend_compile_property_hooks(): a readonly property may have no hooks and
 * a hook list may not be empty; each hook, before Zend compiles its body,
 * may not be on a static property nor final on a private one; an abstract
 * hook (in an interface, or without a body on an abstract property) may
 * not have a body nor be private or final, and any other needs a body;
 * its name is get or set; a get hook has no parameter list, and a set
 * hook exactly one parameter, not by reference, not variadic, without a
 * default value, and typed when the property is and only then. After the
 * body, a second hook of a kind is an error, and so is a set parameter
 * that does not accept the property's type, where that is provable
 * without the class hierarchy (CompileTimeLinker decides the rest). Last,
 * for a class without a parent, zend_verify_hooked_property()
 * (PropertyDeclarations::hooked()). Zend stops at the first error.
 *
 * Preconditions: $class is the class as Zend's messages print it, $flags
 * the class's LocalDeclarationRules flags.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: PropertyDeclarationRules::hookError(hook: $hook, property: $property, class: 'C', flags: 0)
 * References: SPEC-002 §4; Zend/zend_compile.c, zend_compile_prop_decl(),
 * zend_compile_params(), zend_compile_property_hooks(); Zend/zend_API.c,
 * zend_declare_typed_property() (php-src 8.4–8.6).
 *
 * @internal
 */
final class PropertyDeclarationRules
{
    /** The built-in type names; any other name is a class. */
    private const array BUILTIN = [
        'int', 'float', 'string', 'bool', 'array', 'iterable', 'object', 'mixed',
        'null', 'true', 'false', 'callable', 'void', 'never',
    ];

    private function __construct() {}

    /**
     * zend_declare_typed_property(): a set visibility needs a type, and may
     * not be wider than the visibility.
     *
     * @return array{string, int, Span}|null the message, the code and where
     */
    public static function declarationError(PropertyNode|ParamNode $property, string $class): ?array
    {
        $write = $property->writeVisibility();

        if ($write === null) {
            return null;
        }

        $where = "{$class}::\${$property->name()}";
        $error = match (true) {
            $property->type() === null => "Property with asymmetric visibility {$where} must have type",
            MethodShape::rankOf(MethodShape::ofVisibility($property->visibility() ?? Visibility::Public)) > MethodShape::rankOf(MethodShape::ofVisibility($write)) => "Visibility of property {$where} must not be weaker than set visibility",
            default => null,
        };

        return $error === null ? null : [$error, DiagnosticCode::INCOMPATIBLE_INHERITANCE, $property->span()];
    }

    /**
     * zend_compile_property_hooks() before the first hook: hooks on a
     * property readonly by itself (9811) or by its class (9819), then an
     * empty hook list.
     *
     * @return array{string, int, Span}|null
     */
    public static function hooksError(PropertyNode|ParamNode $property, int $flags): ?array
    {
        $empty = $property->attribute('emptyHookList') === true;

        if ($property->hooks() === [] && !$empty) {
            return null;
        }

        return match (true) {
            $property->isReadonly()                                      => ['Hooked properties cannot be readonly', DiagnosticCode::READONLY_WITH_HOOK, $property->span()],
            ($flags & LocalDeclarationRules::IN_READONLY_CLASS) !== 0    => ['Hooked properties cannot be readonly', DiagnosticCode::INCOMPATIBLE_INHERITANCE, $property->span()],
            $empty                                                       => ['Property hook list must not be empty', DiagnosticCode::INVALID_PROPERTY_HOOK, $property->span()],
            default                                                      => null,
        };
    }

    /**
     * A hook as Zend reads it before it compiles the body: where it may be,
     * whether it needs a body, then its name and its parameters.
     *
     * @return array{string, int, Span}|null
     */
    public static function hookError(PropertyHookNode $hook, PropertyNode|ParamNode $property, string $class, int $flags): ?array
    {
        $private = $property->visibility() === Visibility::Private;
        $error   = match (true) {
            $property instanceof PropertyNode && $property->isStatic()   => ['Cannot declare hooks for static property', DiagnosticCode::INCOMPATIBLE_INHERITANCE],
            $hook->isFinal() && $private                                 => ['Property hook cannot be both final and private', DiagnosticCode::INCOMPATIBLE_INHERITANCE],
            self::isAbstract(hook: $hook, property: $property, flags: $flags) => self::abstractHookError(hook: $hook, private: $private),
            $hook->body() === null                                       => ['Non-abstract property hook must have a body', DiagnosticCode::ABSTRACT_HOOK_IN_CONCRETE],
            default                                                      => null,
        };

        return $error === null ? self::signatureError(hook: $hook, where: "{$class}::\${$property->name()}", propertyType: $property->type()) : [$error[0], $error[1], $hook->span()];
    }

    /**
     * A hook as Zend checks it once compiled: a second hook of its kind,
     * then a set parameter that does not accept the property's type.
     *
     * @param array<string, PropertyHookNode> $seen the hooks before it, by kind
     *
     * @return array{string, int, Span}|null
     */
    public static function compiledHookError(PropertyHookNode $hook, PropertyNode|ParamNode $property, string $class, array $seen): ?array
    {
        $kind = self::kind($hook);

        if (isset($seen[$kind])) {
            return ['Cannot redeclare property hook "' . self::name($hook) . '"', DiagnosticCode::INVALID_PROPERTY_HOOK, $hook->span()];
        }

        // A type on one side only is an error before the body (signatureError()): here both or neither.
        $param = $kind === 'set' ? $hook->param() : null;
        $value = $param?->type();

        return $param === null || !$value instanceof TypeNode || self::acceptsAll(accepted: $value, required: $property->type()) ? null
            : [self::varianceMessage(param: $param->name(), where: "{$class}::\${$property->name()}"), DiagnosticCode::SET_PARAM_NOT_CONTRAVARIANT, $param->span()];
    }

    /**
     * zend_verify_hooked_property() on the property of a class without a
     * parent, which Zend checks as it compiles the hooks.
     *
     * @return array{string, int, Span}|null
     */
    public static function hookedError(PropertyNode|ParamNode $property, string $class, int $flags, PhpVersion $version): ?array
    {
        $error = PropertyDeclarations::hooked(
            flags: PropertyDeclarations::declaredFlags(property: $property, interface: ($flags & LocalDeclarationRules::IN_INTERFACE) !== 0),
            owner: [$class, $property->name()],
            version: $version,
        );

        return $error === null ? null : [$error[0], $error[1], $property->span()];
    }

    /** The kind of hook Zend compiles $hook as: `get` or `set`. */
    public static function kind(PropertyHookNode $hook): string
    {
        return $hook->hookKind() === PropertyHookKind::Set ? 'set' : 'get';
    }

    /** "Type of parameter $v of hook C::$p::set must be compatible with property type". */
    public static function varianceMessage(string $param, string $where): string
    {
        return "Type of parameter \${$param} of hook {$where}::set must be compatible with property type";
    }

    /**
     * The name of a hook (get or set, as written), its parameter list,
     * then its parameter.
     *
     * @return array{string, int, Span}|null
     */
    private static function signatureError(PropertyHookNode $hook, string $where, ?Node $propertyType): ?array
    {
        $name  = self::name($hook);
        $kind  = \strtolower($name);
        $count = $hook->attribute('parameterCount') ?? ($hook->param() === null ? null : 1);
        \assert($count === null || \is_int($count)); // Node's attribute bag holds mixed; PhpParser writes parameterCount as an int (E-077).

        $error = match (true) {
            $kind !== 'get' && $kind !== 'set' => "Unknown hook \"{$name}\" for property {$where}, expected \"get\" or \"set\"",
            $count === null                    => null,
            $kind === 'get'                    => "get hook of property {$where} must not have a parameter list",
            $count !== 1                       => "{$name} hook of property {$where} must accept exactly one parameters",
            default                            => self::parameterError(hook: $hook, name: $name, where: $where),
        };

        if ($error !== null) {
            return [$error, DiagnosticCode::INVALID_PROPERTY_HOOK, $hook->span()];
        }

        $param = $count === 1 ? $hook->param() : null;

        return $param !== null && ($param->type() === null) !== ($propertyType === null)
            ? [self::varianceMessage(param: $param->name(), where: $where), DiagnosticCode::SET_PARAM_NOT_CONTRAVARIANT, $param->span()]
            : null;
    }

    /** The one parameter of a set hook: not by reference, not variadic, without a default value. */
    private static function parameterError(PropertyHookNode $hook, string $name, string $where): ?string
    {
        $param = $hook->param();
        \assert($param !== null); // the caller checked that the set hook has one parameter (E-077).
        $what = "Parameter \${$param->name()} of {$name} hook {$where}";

        return match (true) {
            $param->isByRef()           => "{$what} must not be pass-by-reference",
            $param->isVariadic()        => "{$what} must not be variadic",
            $param->default_() !== null => "{$what} must not have a default value",
            default                     => null,
        };
    }

    /** The name of $hook as written. */
    private static function name(PropertyHookNode $hook): string
    {
        /** @var ?string $name the name PhpParser noted when it is not exactly get or set; Node's attribute bag holds mixed (E-077). */
        $name = $hook->attribute('name');

        return $name ?? self::kind($hook);
    }

    /** An abstract hook: in an interface, or without a body on an abstract property. */
    private static function isAbstract(PropertyHookNode $hook, PropertyNode|ParamNode $property, int $flags): bool
    {
        return ($flags & LocalDeclarationRules::IN_INTERFACE) !== 0 || ($property instanceof PropertyNode && $property->isAbstract() && $hook->body() === null);
    }

    /** @return array{string, int}|null */
    private static function abstractHookError(PropertyHookNode $hook, bool $private): ?array
    {
        $error = match (true) {
            $hook->body() !== null => 'Abstract property hook cannot have body',
            $private               => 'Property hook cannot be both abstract and private',
            $hook->isFinal()       => 'Property hook cannot be both abstract and final',
            default                => null,
        };

        return $error === null ? null : [$error, DiagnosticCode::INCOMPATIBLE_INHERITANCE];
    }

    /**
     * Whether a set parameter of type $accepted accepts every value of the
     * property's type $required, as far as built-in types prove it: true
     * when it does or when a class decides it.
     */
    private static function acceptsAll(TypeNode $accepted, ?Node $required): bool
    {
        $accepted = self::members($accepted);
        $required = $required instanceof TypeNode ? self::members($required) : null;

        if ($accepted === null || $required === null || \in_array(needle: 'mixed', haystack: $accepted, strict: true)) {
            return true;
        }

        foreach ($required as $type) {
            if (!self::accepts(accepted: $accepted, type: $type)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the built-in types $accepted take every value of $type, one
     * built-in type: itself, or iterable for array and bool for true and
     * false (zend_perform_covariant_type_check(): a type may not add one).
     *
     * @param list<string> $accepted
     */
    private static function accepts(array $accepted, string $type): bool
    {
        return \in_array(needle: $type, haystack: $accepted, strict: true)
            || ($type === 'array' && \in_array(needle: 'iterable', haystack: $accepted, strict: true))
            || (($type === 'true' || $type === 'false') && \in_array(needle: 'bool', haystack: $accepted, strict: true));
    }

    /**
     * @return list<string>|null built-in member names, null if any is a
     *         class or an intersection, whose name is none of them
     */
    private static function members(TypeNode $type): ?array
    {
        $parts = $type->parts() === [] ? [$type] : $type->parts();
        $names = $type->isNullable() ? ['null'] : [];

        foreach ($parts as $part) {
            // A qualified built-in name is not one: "must be unqualified".
            $name = $part instanceof TypeNode ? \strtolower($part->name()) : '';

            if (!\in_array(needle: $name, haystack: self::BUILTIN, strict: true)) {
                return null;
            }

            $names[] = $name;
        }

        return $names;
    }
}
