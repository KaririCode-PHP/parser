<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Decl\PropertyHookNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\Visibility;

/**
 * The rules of Zend's inheritance on hooked properties: the set
 * visibility a declaration keeps, a property once it overrides another
 * (do_inherit_property()), and zend_verify_hooked_property() on the
 * flags a property has once linked, which Inheritance checks as it links
 * a class and PropertyDeclarationRules as Zend compiles one without a
 * parent.
 *
 * Preconditions: none.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: PropertyDeclarations::hooked(flags: $flags, owner: ['C', 'p'], version: PhpVersion::Php86)
 * References: ADR-018; Zend/zend_API.c, zend_declare_typed_property();
 * Zend/zend_inheritance.c, do_inherit_property(), zend_verify_hooked_property()
 * (php-src 8.4–8.6).
 *
 * @internal
 */
final class PropertyDeclarations
{
    /** The flags of a hook by its kind (PropertyHookKind). */
    private const array HOOK_KINDS = [
        'Get'      => MemberShape::GET_HOOK,
        'GetByRef' => MemberShape::GET_HOOK | MemberShape::GET_BY_REFERENCE,
        'Set'      => MemberShape::SET_HOOK,
    ];

    private function __construct() {}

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
                $flags |= self::inheritedHookFlags($hook, $set);
            }
        }

        return new MemberShape(name: $property->name, scope: $property->scope, flags: $flags, type: $property->type, span: $property->span, hooks: $hooks);
    }

    /** Flags introduced by a hook inherited from the parent. */
    private static function inheritedHookFlags(MethodShape $hook, bool $set): int
    {
        return ($set ? MemberShape::SET_HOOK : MemberShape::GET_HOOK)
            | ($hook->is(MethodShape::ABSTRACT) ? MemberShape::ABSTRACT_HOOK : 0)
            | ($hook->is(MethodShape::RETURNS_REFERENCE) ? MemberShape::GET_BY_REFERENCE : 0);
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

    /** The flags hooked() reads of a property as it is declared, in an interface or not. */
    public static function declaredFlags(PropertyNode|ParamNode $property, bool $interface): int
    {
        $flags = self::writeVisibility(visibility: $property->visibility() ?? Visibility::Public, write: $property->writeVisibility());

        if ($interface || PropertyNode::hooksAreVirtual($property->hooks(), $property->name())) {
            $flags |= MemberShape::VIRTUAL;
        }

        if ($property instanceof PropertyNode) {
            $flags |= ($property->default_() !== null ? MemberShape::DEFAULT : 0) | ($property->isAbstract() ? MethodShape::ABSTRACT : 0);
        }

        foreach ($property->hooks() as $hook) {
            $flags |= self::hookFlags(hook: $hook, property: $property, interface: $interface);
        }

        return $flags;
    }

    /** The flags of $hook, a hook of $property: an abstract one in an interface, or without a body on an abstract property. */
    private static function hookFlags(PropertyHookNode $hook, PropertyNode|ParamNode $property, bool $interface): int
    {
        $flags = self::HOOK_KINDS[$hook->hookKind()->name];

        return $interface || ($property instanceof PropertyNode && $property->isAbstract() && $hook->body() === null) ? $flags | MemberShape::ABSTRACT_HOOK : $flags;
    }
}
