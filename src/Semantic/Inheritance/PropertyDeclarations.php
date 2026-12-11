<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic\Inheritance;

use KaririCode\Parser\AST\Decl\ParamNode;
use KaririCode\Parser\AST\Decl\PropertyHookNode;
use KaririCode\Parser\AST\Decl\PropertyNode;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\Visibility;

/**
 * The checks Zend makes on a property, declared or promoted, as it adds
 * it to its class: a set visibility needs a type and may not be wider
 * than the visibility; hooks may not be declared on a static property,
 * nor be final and private, nor, when abstract, have a body or be private
 * or final; and, for a class without a parent, the hooked property
 * itself (zend_verify_hooked_property()), which Zend checks for the
 * other classes when it links them, as Inheritance does. The rules
 * PhpTypeChecker reports (hooks on a readonly property, a hook without a
 * body, the type of a set parameter) are left to it: a class with one of
 * those errors is not linked.
 *
 * Preconditions: none.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: PropertyDeclarations::error(property: $node, class: $class, version: PhpVersion::Php86)
 * References: ADR-018; Zend/zend_API.c, zend_declare_typed_property();
 * Zend/zend_compile.c, zend_compile_property_hooks(); Zend/zend_inheritance.c,
 * zend_verify_hooked_property() (php-src 8.4–8.6).
 *
 * @internal
 */
final class PropertyDeclarations
{
    private function __construct() {}

    /**
     * The first error Zend reports declaring $property in $class, and its
     * code (hooked()), or null.
     *
     * @return array{string, int}|null
     */
    public static function error(PropertyNode|ParamNode $property, ClassShape $class, PhpVersion $version): ?array
    {
        $hooks = $property->hooks();
        $write = $property->writeVisibility();

        if ($hooks === [] && $write === null) {
            return null;
        }

        $name       = Declaration::scope($class);
        $visibility = $property->visibility() ?? Visibility::Public;
        $error      = self::visibilityError(property: $property, where: $name . '::$' . $property->name(), write: $write)
            ?? self::hookError(property: $property, class: $class);

        if ($error !== null) {
            return [$error, DiagnosticCode::INCOMPATIBLE_INHERITANCE];
        }

        return $class->parentName === null && $hooks !== [] ? self::hooked(flags: self::flags(property: $property, class: $class, visibility: $visibility), owner: [$name, $property->name()], version: $version) : null;
    }

    /**
     * The set visibility zend_declare_typed_property() keeps, only one
     * stricter than the visibility; private(set) makes the property final.
     */
    public static function writeVisibility(Visibility $visibility, ?Visibility $write): int
    {
        return match (true) {
            $write === Visibility::Private && $visibility !== Visibility::Private => MemberShape::PRIVATE_SET | MethodShape::FINAL,
            $write === Visibility::Protected && $visibility === Visibility::Public => MemberShape::PROTECTED_SET,
            default                                                               => 0,
        };
    }

    /**
     * zend_verify_hooked_property() on a property with hooks, from the
     * flags it has once linked: a default value on a virtual property, a
     * get by reference beside a set on a backed one (9810, SPEC-001), an
     * abstract property without an abstract hook, a set visibility on a
     * virtual property with one hook. The first two exclude each other.
     * Every error but the get by reference is 9819 (ADR-018).
     *
     * @param array{string, string} $owner the class as Zend prints it, and the property's name
     *
     * @return array{string, int}|null the error and its code
     */
    public static function hooked(int $flags, array $owner, PhpVersion $version): ?array
    {
        [$class, $name] = $owner;
        $virtual        = ($flags & MemberShape::VIRTUAL) !== 0;
        $hooks          = $flags & (MemberShape::GET_HOOK | MemberShape::SET_HOOK);
        $where          = "{$class}::\${$name}";

        if (!$virtual && ($flags & (MemberShape::GET_BY_REFERENCE | MemberShape::SET_HOOK)) === (MemberShape::GET_BY_REFERENCE | MemberShape::SET_HOOK)) {
            return ["Get hook of backed property {$class}::{$name} with set hook may not return by reference", DiagnosticCode::GET_BY_REF_WITH_SET];
        }

        $error = match (true) {
            $virtual && ($flags & MemberShape::DEFAULT) !== 0 => "Cannot specify default value for virtual hooked property {$where}",
            ($flags & (MethodShape::ABSTRACT | MemberShape::ABSTRACT_HOOK)) === MethodShape::ABSTRACT => "Abstract property {$where} must specify at least one abstract hook",
            $virtual && ($flags & (MemberShape::PRIVATE_SET | MemberShape::PROTECTED_SET)) !== 0 && $hooks !== (MemberShape::GET_HOOK | MemberShape::SET_HOOK) => self::oneHook(set: $hooks === MemberShape::SET_HOOK, version: $version) . " virtual property {$where} must not specify asymmetric visibility",
            default => null,
        };

        return $error === null ? null : [$error, DiagnosticCode::INCOMPATIBLE_INHERITANCE];
    }

    /**
     * $property once it overrides $parent (do_inherit_property()): over a
     * backed property it is backed too, and it takes the parent's hooks it
     * lacks (inherit_property_hook()), but an abstract one whose operation
     * a backed property implements: get, and set unless readonly.
     */
    public static function inherit(MemberShape $property, MemberShape $parent): MemberShape
    {
        $flags = $property->flags;
        $hooks = $property->hooks;

        if (!$property->is(MethodShape::STATIC) && !$parent->is(MemberShape::VIRTUAL)) {
            $flags &= ~MemberShape::VIRTUAL;
        }

        foreach ($parent->hooks as $kind => $hook) {
            $set   = $kind === 'set';
            $taken = !isset($hooks[$kind]) && (!$hook->is(MethodShape::ABSTRACT) || !self::implements(flags: $flags, set: $set));

            if ($taken) {
                $hooks[$kind] = $hook;
                $flags |= ($set ? MemberShape::SET_HOOK : MemberShape::GET_HOOK) | ($hook->is(MethodShape::ABSTRACT) ? MemberShape::ABSTRACT_HOOK : 0)
                    | ($hook->is(MethodShape::RETURNS_REFERENCE) ? MemberShape::GET_BY_REFERENCE : 0);
            }
        }

        return new MemberShape(name: $property->name, scope: $property->scope, flags: $flags, type: $property->type, span: $property->span, hooks: $hooks);
    }

    /** property_has_operation(): a hook of $kind, or the operation a backed property has. */
    public static function hasOperation(MemberShape $property, string $kind): bool
    {
        return isset($property->hooks[$kind]) || self::implements(flags: $property->flags, set: $kind === 'set');
    }

    /** property_has_operation() without hooks: a backed property gets, and sets unless readonly. */
    private static function implements(int $flags, bool $set): bool
    {
        return ($flags & MemberShape::VIRTUAL) === 0 && (!$set || ($flags & MemberShape::READ_ONLY) === 0);
    }

    /** Before PHP 8.6 a virtual property with one hook is read-only or write-only. */
    private static function oneHook(bool $set, PhpVersion $version): string
    {
        if ($version === PhpVersion::Php86) {
            return $set ? 'set-only' : 'get-only';
        }

        return $set ? 'Write-only' : 'Read-only';
    }

    /** zend_declare_typed_property(): an explicit set visibility. */
    private static function visibilityError(PropertyNode|ParamNode $property, string $where, ?Visibility $write): ?string
    {
        if ($write === null) {
            return null;
        }

        if ($property->type() === null) {
            return "Property with asymmetric visibility {$where} must have type";
        }

        return MethodShape::rankOf(self::modifiers($property->visibility() ?? Visibility::Public)) > MethodShape::rankOf(self::modifiers($write))
            ? "Visibility of property {$where} must not be weaker than set visibility"
            : null;
    }

    /**
     * zend_compile_property_hooks(): a property of a readonly class (an
     * explicitly readonly one is PhpTypeChecker's 9811), then hook by hook.
     */
    private static function hookError(PropertyNode|ParamNode $property, ClassShape $class): ?string
    {
        $static  = $property instanceof PropertyNode && $property->isStatic();
        $private = $property->visibility() === Visibility::Private;

        if ($property->hooks() !== [] && $class->is(ClassShape::READ_ONLY)) {
            return 'Hooked properties cannot be readonly';
        }

        foreach ($property->hooks() as $hook) {
            $error = match (true) {
                $static                       => 'Cannot declare hooks for static property',
                $hook->isFinal() && $private  => 'Property hook cannot be both final and private',
                self::isAbstract(hook: $hook, property: $property, class: $class) => self::abstractHookError(hook: $hook, private: $private),
                default                       => null,
            };

            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /** An abstract hook: in an interface, or without a body on an abstract property. */
    private static function isAbstract(PropertyHookNode $hook, PropertyNode|ParamNode $property, ClassShape $class): bool
    {
        return $class->is(ClassShape::INTERFACE) || ($property instanceof PropertyNode && $property->isAbstract() && $hook->body() === null);
    }

    private static function abstractHookError(PropertyHookNode $hook, bool $private): ?string
    {
        return match (true) {
            $hook->body() !== null => 'Abstract property hook cannot have body',
            $private               => 'Property hook cannot be both abstract and private',
            $hook->isFinal()       => 'Property hook cannot be both abstract and final',
            default                => null,
        };
    }

    /** The flags hooked() reads of a property as it is declared. */
    private static function flags(PropertyNode|ParamNode $property, ClassShape $class, Visibility $visibility): int
    {
        $flags = self::writeVisibility(visibility: $visibility, write: $property->writeVisibility());

        if ($class->is(ClassShape::INTERFACE) || PropertyNode::hooksAreVirtual($property->hooks(), $property->name())) {
            $flags |= MemberShape::VIRTUAL;
        }

        if ($property instanceof PropertyNode) {
            $flags |= ($property->default_() !== null ? MemberShape::DEFAULT : 0) | ($property->isAbstract() ? MethodShape::ABSTRACT : 0);
        }

        foreach ($property->hooks() as $hook) {
            $flags |= ($hook->hookKind() === PropertyHookKind::Set ? MemberShape::SET_HOOK : MemberShape::GET_HOOK)
                | (self::isAbstract(hook: $hook, property: $property, class: $class) ? MemberShape::ABSTRACT_HOOK : 0)
                | ($hook->hookKind() === PropertyHookKind::GetByRef ? MemberShape::GET_BY_REFERENCE : 0);
        }

        return $flags;
    }

    private static function modifiers(Visibility $visibility): int
    {
        return match ($visibility) {
            Visibility::Private   => MethodShape::PRIVATE,
            Visibility::Protected => MethodShape::PROTECTED,
            Visibility::Public    => 0,
        };
    }
}
