<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic\Inheritance;

/**
 * The type checks of Zend's inheritance: whether a type is covariant with
 * another (every child type a subtype of the parent's), a method's
 * signature compatible with the one it overrides, and a property's or a
 * class constant's type compatible with the inherited one. A check that
 * needs a class the table does not know is Unresolved, which makes Zend
 * link the class at run time instead of while it compiles.
 *
 * Preconditions: types are resolved TypeShapes; each scope is the class
 * that declares the member, as Zend passes it.
 * Thread-safety: not thread-safe; reads the table it is given.
 * Side effects: none.
 * Example: $variance->implementation(child: $own, parent: $inherited)
 * References: Zend/zend_inheritance.c, zend_perform_covariant_type_check(),
 * zend_is_class_subtype_of_type(), zend_is_intersection_subtype_of_type(),
 * zend_type_permits_self(), zend_do_perform_implementation_check(),
 * full_property_types_compatible(), class_constant_types_compatible()
 * (php-src 8.4–8.6).
 *
 * @internal
 */
final readonly class Variance
{
    /**
     * @param bool $closures whether Closure satisfies `callable` and a final
     *                       class's self a `static` (PHP 8.5 and later)
     */
    public function __construct(private ClassTable $classes, private bool $closures = true) {}

    /** zend_do_perform_implementation_check(): $child overriding $parent. */
    public function implementation(MethodShape $child, MethodShape $parent): InheritanceStatus
    {
        if ($parent->required < $child->required
            || ($parent->is(MethodShape::RETURNS_REFERENCE) && !$child->is(MethodShape::RETURNS_REFERENCE))
            || ($parent->isVariadic() && !$child->isVariadic())) {
            return InheritanceStatus::Error;
        }

        $status = $this->parameters(child: $child, parent: $parent);

        return $status === InheritanceStatus::Error || $parent->returnType === null
            ? $status
            : $this->returnType(child: $child, parent: $parent, parameters: $status);
    }

    /**
     * The return type of zend_do_perform_implementation_check(): a child
     * may only leave it out, or break it, when it is tentative, which
     * deprecates instead (Warning).
     */
    private function returnType(MethodShape $child, MethodShape $parent, InheritanceStatus $parameters): InheritanceStatus
    {
        if ($parent->returnType === null) {
            return $parameters;
        }

        if ($child->returnType === null) {
            return match (true) {
                !$parent->tentative                          => InheritanceStatus::Error,
                $parameters === InheritanceStatus::Success  => InheritanceStatus::Warning,
                default                                      => $parameters,
            };
        }

        $return = $this->covariant(feScope: $child->scope, fe: $child->returnType, protoScope: $parent->scope, proto: $parent->returnType);

        return match (true) {
            $return === InheritanceStatus::Success                    => $parameters,
            $return === InheritanceStatus::Error && $parent->tentative => InheritanceStatus::Warning,
            default                                                    => $return,
        };
    }

    /**
     * full_property_types_compatible(): the type of $child against the one
     * of $parent, both ways unless the variance of $parent allows one.
     */
    public function propertyTypes(MemberShape $child, MemberShape $parent): InheritanceStatus
    {
        if ($child->type === null || $parent->type === null) {
            return $child->type === $parent->type ? InheritanceStatus::Success : InheritanceStatus::Error;
        }

        $variance = $parent->variance();
        $narrower = $variance === -1 ? InheritanceStatus::Success
            : $this->covariant(feScope: $child->scope, fe: $child->type, protoScope: $parent->scope, proto: $parent->type);
        $wider = $variance === 1 ? InheritanceStatus::Success
            : $this->covariant(feScope: $parent->scope, fe: $parent->type, protoScope: $child->scope, proto: $child->type);

        return match (true) {
            $narrower === InheritanceStatus::Success && $wider === InheritanceStatus::Success => InheritanceStatus::Success,
            $narrower === InheritanceStatus::Error || $wider === InheritanceStatus::Error     => InheritanceStatus::Error,
            default                                                                           => InheritanceStatus::Unresolved,
        };
    }

    /** class_constant_types_compatible(): $parent has a type. */
    public function constantTypes(MemberShape $child, MemberShape $parent): InheritanceStatus
    {
        if ($child->type === null || $parent->type === null) {
            return InheritanceStatus::Error;
        }

        return $this->covariant(feScope: $child->scope, fe: $child->type, protoScope: $parent->scope, proto: $parent->type);
    }

    /** zend_perform_covariant_type_check(): whether $fe is a subtype of $proto. */
    public function covariant(ClassShape $feScope, TypeShape $fe, ClassShape $protoScope, TypeShape $proto): InheritanceStatus
    {
        if ($proto->mask === TypeShape::ANY && $proto->names === [] && !$fe->allows(TypeShape::VOID)) {
            return InheritanceStatus::Success;
        }

        $added = $this->addedTypes(fe: $fe, proto: $proto, self: $feScope);

        if ($added !== null) {
            return $added;
        }

        return $fe->intersection
            ? $this->intersectionCovariant(feScope: $feScope, fe: $fe, protoScope: $protoScope, proto: $proto)
            : $this->unionCovariant(feScope: $feScope, fe: $fe, protoScope: $protoScope, proto: $proto);
    }

    /** Each class of the union $fe (or bracketed intersection) a subtype of $proto. */
    private function unionCovariant(ClassShape $feScope, TypeShape $fe, ClassShape $protoScope, TypeShape $proto): InheritanceStatus
    {
        $unresolved = false;

        foreach ($fe->names as $name) {
            $status = \is_array($name)
                ? $this->intersectionSubtypeOfType(feScope: $feScope, fe: $name, protoScope: $protoScope, proto: $proto)
                : $this->classSubtypeOfType(feScope: $feScope, feName: $name, protoScope: $protoScope, proto: $proto);

            if ($status === InheritanceStatus::Error) {
                return $status;
            }

            $unresolved = $unresolved || $status === InheritanceStatus::Unresolved;
        }

        return $unresolved ? InheritanceStatus::Unresolved : InheritanceStatus::Success;
    }

    /**
     * Built-in types may be removed, not added: `static` may replace a
     * type the class satisfies, and `never` is the bottom type. Null when
     * the class names decide.
     */
    private function addedTypes(TypeShape $fe, TypeShape $proto, ClassShape $self): ?InheritanceStatus
    {
        $added = $fe->mask & ~$proto->mask;

        if (($added & TypeShape::STATIC) !== 0 && $this->permitsSelf(type: $proto, self: $self)) {
            $added &= ~TypeShape::STATIC;
        }

        return match ($added) {
            0               => null,
            TypeShape::NEVER => InheritanceStatus::Success,
            default         => InheritanceStatus::Error,
        };
    }

    /** The parameters of zend_do_perform_implementation_check(), pairwise. */
    private function parameters(MethodShape $child, MethodShape $parent): InheritanceStatus
    {
        $status = InheritanceStatus::Success;
        $count  = max(\count($parent->params), \count($child->params));

        for ($i = 0; $i < $count; ++$i) {
            $proto = self::parameter(method: $parent, index: $i);

            if ($proto === null) {
                continue;
            }

            $fe = self::parameter(method: $child, index: $i);

            if ($fe === null) {
                return InheritanceStatus::Error;
            }

            $local = $this->parameterType(child: $child, fe: $fe, parent: $parent, proto: $proto);

            if ($local === InheritanceStatus::Error || $fe->mode !== $proto->mode) {
                return InheritanceStatus::Error;
            }

            if ($local === InheritanceStatus::Unresolved) {
                $status = $local;
            }
        }

        return $status;
    }

    /** The parameter at $index, the variadic one standing for those past the end. */
    private static function parameter(MethodShape $method, int $index): ?ParamShape
    {
        $param = $method->params[$index] ?? null;
        $last  = array_key_last($method->params);

        if ($param !== null || $last === null || !$method->isVariadic()) {
            return $param;
        }

        return $method->params[$last];
    }

    /** zend_do_perform_arg_type_hint_check(): contravariant. */
    private function parameterType(MethodShape $child, ParamShape $fe, MethodShape $parent, ParamShape $proto): InheritanceStatus
    {
        if ($fe->type === null || ($fe->type->mask === TypeShape::ANY && $fe->type->names === [])) {
            return InheritanceStatus::Success;
        }

        if ($proto->type === null) {
            return InheritanceStatus::Error;
        }

        return $this->covariant(feScope: $parent->scope, fe: $proto->type, protoScope: $child->scope, proto: $fe->type);
    }

    /** The covariance of a pure intersection type $fe. */
    private function intersectionCovariant(ClassShape $feScope, TypeShape $fe, ClassShape $protoScope, TypeShape $proto): InheritanceStatus
    {
        /** @var list<string> $members */
        $members = $fe->names;
        $exit    = $proto->intersection ? InheritanceStatus::Error : InheritanceStatus::Success;
        $status  = $this->intersectionSubtypeOfType(feScope: $feScope, fe: $members, protoScope: $protoScope, proto: $proto);

        if ($status === $exit || $status === InheritanceStatus::Unresolved) {
            return $status;
        }

        return $exit === InheritanceStatus::Error ? InheritanceStatus::Success : InheritanceStatus::Error;
    }

    /** zend_is_class_subtype_of_type(): the class $feName against the whole $proto. */
    private function classSubtypeOfType(ClassShape $feScope, string $feName, ClassShape $protoScope, TypeShape $proto): InheritanceStatus
    {
        $special = $this->specialSubtype(feScope: $feScope, feName: $feName, proto: $proto);

        if ($special === InheritanceStatus::Success) {
            return $special;
        }

        $unresolved = $special === InheritanceStatus::Unresolved;

        foreach ($proto->names as $single) {
            $status = \is_array($single)
                ? $this->classSubtypeOfType(feScope: $feScope, feName: $feName, protoScope: $protoScope, proto: new TypeShape(names: $single, mask: 0, intersection: true))
                : $this->classSubtypeOfClass(feScope: $feScope, feName: $feName, protoScope: $protoScope, protoName: $single);

            if ($status === InheritanceStatus::Unresolved) {
                $unresolved = true;
            } elseif (($status === InheritanceStatus::Success) !== $proto->intersection) {
                return $status;
            }
        }

        if ($unresolved) {
            return InheritanceStatus::Unresolved;
        }

        return $proto->intersection ? InheritanceStatus::Success : InheritanceStatus::Error;
    }

    /**
     * The rules zend_is_class_subtype_of_type() applies before the names:
     * any class is an `object`; from PHP 8.5, Closure a `callable`, and
     * the scope itself a `static` of a final class. Error stands for "no
     * rule applies".
     */
    private function specialSubtype(ClassShape $feScope, string $feName, TypeShape $proto): InheritanceStatus
    {
        $mask = TypeShape::OBJECT | ($this->closures ? TypeShape::CALLABLE | ($feScope->is(ClassShape::FINAL) ? TypeShape::STATIC : 0) : 0);

        if (($proto->mask & $mask) === 0) {
            return InheritanceStatus::Error;
        }

        $fe = $this->classes->lookup(name: $feName, scope: $feScope);

        if ($fe === null) {
            return InheritanceStatus::Unresolved;
        }

        return $this->matchesSpecialRule(fe: $fe, feScope: $feScope, proto: $proto)
            ? InheritanceStatus::Success
            : InheritanceStatus::Error;
    }

    private function matchesSpecialRule(ClassShape $fe, ClassShape $feScope, TypeShape $proto): bool
    {
        if ($proto->allows(TypeShape::OBJECT)) {
            return true;
        }

        return $this->closures && (
            ($proto->allows(TypeShape::CALLABLE) && $fe->key() === 'closure')
            || ($proto->allows(TypeShape::STATIC) && $feScope->is(ClassShape::FINAL) && $fe === $feScope)
        );
    }

    /** One class name against one class name, as zend_is_class_subtype_of_type() compares them. */
    private function classSubtypeOfClass(ClassShape $feScope, string $feName, ClassShape $protoScope, string $protoName): InheritanceStatus
    {
        if (strcasecmp($feName, $protoName) === 0) {
            return InheritanceStatus::Success;
        }

        $fe    = $this->classes->lookup(name: $feName, scope: $feScope);
        $proto = $this->classes->lookup(name: $protoName, scope: $protoScope);

        if ($fe === null || $proto === null) {
            return InheritanceStatus::Unresolved;
        }

        return $fe->isSubtypeOf($proto) ? InheritanceStatus::Success : InheritanceStatus::Error;
    }

    /**
     * zend_is_intersection_subtype_of_type(): the intersection $fe against
     * $proto, whose members it must each satisfy when $proto is an
     * intersection, and one of when it is a union.
     *
     * @param list<string> $fe
     */
    private function intersectionSubtypeOfType(ClassShape $feScope, array $fe, ClassShape $protoScope, TypeShape $proto): InheritanceStatus
    {
        $object = $proto->allows(TypeShape::OBJECT) ? $this->knownMember(scope: $feScope, members: $fe) : InheritanceStatus::Error;

        if ($object === InheritanceStatus::Success) {
            return $object;
        }

        $unresolved = $object === InheritanceStatus::Unresolved;
        $exit       = $proto->intersection ? InheritanceStatus::Error : InheritanceStatus::Success;

        foreach ($proto->names as $single) {
            $status = \is_array($single)
                ? $this->intersectionSubtypeOfType(feScope: $feScope, fe: $fe, protoScope: $protoScope, proto: new TypeShape(names: $single, mask: 0, intersection: true))
                : $this->intersectionSubtypeOfClass(feScope: $feScope, fe: $fe, protoScope: $protoScope, protoName: $single);

            if ($status === $exit) {
                return $status;
            }

            $unresolved = $unresolved || $status === InheritanceStatus::Unresolved;
        }

        if ($unresolved) {
            return InheritanceStatus::Unresolved;
        }

        return $exit === InheritanceStatus::Error ? InheritanceStatus::Success : InheritanceStatus::Error;
    }

    /**
     * An intersection is an `object` once one of its classes is known:
     * Success; Unresolved when none is; Error for an empty one.
     *
     * @param list<string> $members
     */
    private function knownMember(ClassShape $scope, array $members): InheritanceStatus
    {
        foreach ($members as $name) {
            if ($this->classes->lookup(name: $name, scope: $scope) !== null) {
                return InheritanceStatus::Success;
            }
        }

        return $members === [] ? InheritanceStatus::Error : InheritanceStatus::Unresolved;
    }

    /**
     * zend_is_intersection_subtype_of_class(): one member of $fe is $protoName or a subtype.
     *
     * @param list<string> $fe
     */
    private function intersectionSubtypeOfClass(ClassShape $feScope, array $fe, ClassShape $protoScope, string $protoName): InheritanceStatus
    {
        $unresolved = false;

        foreach ($fe as $name) {
            $status = $this->classSubtypeOfClass(feScope: $feScope, feName: $name, protoScope: $protoScope, protoName: $protoName);

            if ($status === InheritanceStatus::Success) {
                return $status;
            }

            $unresolved = $unresolved || $status === InheritanceStatus::Unresolved;
        }

        return $unresolved ? InheritanceStatus::Unresolved : InheritanceStatus::Error;
    }

    /** zend_type_permits_self(): whether $self satisfies $type, so `static` may replace it. */
    private function permitsSelf(TypeShape $type, ClassShape $self): bool
    {
        if ($type->allows(TypeShape::OBJECT)) {
            return true;
        }

        foreach ($type->names as $name) {
            $class = \is_string($name) ? $this->classes->lookup(name: $name, scope: $self) : null;

            if ($class !== null && $self->isSubtypeOf($class)) {
                return true;
            }
        }

        return false;
    }
}
