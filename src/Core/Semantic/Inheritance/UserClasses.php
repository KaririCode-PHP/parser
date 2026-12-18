<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Semantic\PropertyDeclarationRules;
use KaririCode\Parser\ValueObject\Span;

/**
 * Reads a class-like declaration as Zend compiles it into a class entry:
 * its resolved name, kind and modifiers, parent and interfaces, and its own
 * methods, properties (promoted ones included) and constants, with types
 * resolved, `self` and `parent` replaced by the names they stand for, a
 * `null` default making a parameter's type nullable, and defaults printed
 * as Zend prints them. It also tells whether Zend may link the class while
 * it compiles: not when it implements an interface, uses a trait, or has a
 * set hook whose parameter type Zend cannot check yet.
 *
 * Preconditions: $scope is the namespace section the declaration is in.
 * Thread-safety: not thread-safe; reads the class table it is given.
 * Side effects: none.
 * A set parameter whose type Zend can compare with the property's only
 * with the classes it knows is checked here; the other declaration checks
 * of a property are PhpTypeChecker's (PropertyDeclarationRules).
 *
 * Example: [$class, $simple, $error] = (new UserClasses($table, PhpVersion::Php86))->read($node, $scope)
 * References: Zend/zend_compile.c, zend_compile_class_decl(),
 * zend_compile_params(), zend_begin_method_decl(), zend_compile_prop_decl(),
 * zend_verify_property_hook_variance() (php-src 8.4–8.6).
 *
 * @internal
 */
final class UserClasses
{
    /** Distinguishes anonymous classes, whose names Zend makes unique. */
    private int $anonymous = 0;

    public function __construct(private readonly ClassTable $classes, private readonly PhpVersion $version) {}

    /**
     * The class entry of $node, whether Zend may link it while it compiles
     * (no interfaces, no traits, no pending hook check), and the first
     * error Zend reports as it adds a member (declarationError()), after
     * which it reads no further. The tables of members are read when a
     * check needs them (ClassShape::complete()): most classes are never
     * linked while their file compiles.
     *
     * @return array{ClassShape, bool, ?array{string, Span, int, int}}
     */
    public function read(Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode $node, NameScope $scope): array
    {
        $class    = $this->shape(node: $node, scope: $scope);
        $simple   = $class->interfaceNames === [];
        $declared = [];

        foreach ($node->members() as $member) {
            $error = $this->declarationError(member: $member, class: $class, context: [$scope, $declared]);

            if ($error !== null) {
                return [$class, false, $error];
            }

            if ($member instanceof Decl\MethodNode) {
                $declared[strtolower($member->name())] = true;
            }

            $simple = $simple && !$member instanceof Decl\TraitUseNode && !$this->pendingSetCheck(member: $member, class: $class, scope: $scope);
            self::note(member: $member, class: $class, scope: $scope);
        }

        $class->pending = function () use ($node, $class, $scope): void {
            $this->members(node: $node, class: $class, scope: $scope);
        };

        return [$class, $simple, null];
    }

    /**
     * An anonymous class: the name Zend prints (Declaration::anonymous()),
     * then a NUL byte and a number that keep it apart from the others.
     *
     * @param \Closure(Node): string $named
     */
    private function anonymousName(Decl\ClassNode $node, \Closure $named): string
    {
        $parent    = $node->extends_();
        $interface = $node->implements_()[0] ?? null;

        return Declaration::anonymous(parent: $parent === null ? null : $named($parent), interface: $interface === null ? null : $named($interface)) . "\0" . ++$this->anonymous;
    }

    /**
     * The first error Zend reports as it declares $member, and the offset
     * it has reached then: a method's as it begins it (MethodDeclarations),
     * the set hooks of a constructor's promoted properties, then its
     * signature if magic, once it has compiled the body (MagicMethods); or
     * a property's set hooks (hookVarianceError()).
     *
     * @param array{NameScope, array<string, true>} $context the names, and the methods declared before $member
     *
     * @return array{string, Span, int, int}|null the message, where, the code, and the offset Zend reports it at
     */
    private function declarationError(Node $member, ClassShape $class, array $context): ?array
    {
        [$scope, $declared] = $context;

        if ($member instanceof Decl\PropertyNode) {
            return $this->hookVarianceError(property: $member, class: $class, scope: $scope);
        }

        if (!$member instanceof Decl\MethodNode) {
            return null;
        }

        $span  = $member->span();
        $error = MethodDeclarations::error(method: $member, class: $class, context: [$this->version, isset($declared[strtolower($member->name())])]);

        if ($error !== null) {
            return [$error, $span, DiagnosticCode::INCOMPATIBLE_INHERITANCE, $span->startOffset];
        }

        // A parameter with hooks is promoted; outside a constructor, an error the type checker reports first.
        foreach ($member->params() as $param) {
            $error = $this->hookVarianceError(property: $param, class: $class, scope: $scope);

            if ($error !== null) {
                return $error;
            }
        }

        $error = MagicMethods::error(method: $member, class: $class, context: [$scope, $this->version]);

        return $error === null ? null : [$error, $span, DiagnosticCode::INCOMPATIBLE_INHERITANCE, $span->endOffset];
    }

    /**
     * zend_verify_property_hook_variance() as Zend compiles a set hook: a
     * parameter whose type does not accept the property's, where the
     * classes Zend knows decide it, is an error once the hook is compiled.
     *
     * @return array{string, Span, int, int}|null
     */
    private function hookVarianceError(Decl\PropertyNode|Decl\ParamNode $property, ClassShape $class, NameScope $scope): ?array
    {
        $set = $this->hookParameterVariance(property: $property, class: $class, scope: $scope);

        if ($set === null || $set[0] !== InheritanceStatus::Error) {
            return null;
        }

        [, $hook, $param] = $set;
        $where            = Declaration::scope($class) . '::$' . $property->name();

        return [PropertyDeclarationRules::varianceMessage(param: $param->name(), where: $where), $param->span(), DiagnosticCode::SET_PARAM_NOT_CONTRAVARIANT, $hook->span()->endOffset];
    }

    /**
     * What the checks of a class Zend links without a parent need, without
     * the tables: the first members with `#[\Override]`, and whether a
     * member is abstract (a method, or a hook without a body).
     */
    private static function note(Node $member, ClassShape $class, NameScope $scope): void
    {
        if ($member instanceof Decl\MethodNode) {
            self::noteMethod(member: $member, class: $class, scope: $scope);
        } elseif ($member instanceof Decl\PropertyNode) {
            foreach ($member->hooks() as $hook) {
                $class->abstract = $class->abstract || $hook->body() === null;
            }

            $override = self::overrides(groups: $member->attributeGroups(), scope: $scope);

            if ($class->overrides[1] === null && $override) {
                $class->overrides[1] = [$member->name(), $member->span(), false];
            }

            $class->overrides[2] ??= self::propertyOverride(property: [$member->name(), $member->span(), $override], hooks: $member->hooks(), scope: $scope);
        }
    }

    /** note() for a method, and the properties its constructor promotes. */
    private static function noteMethod(Decl\MethodNode $member, ClassShape $class, NameScope $scope): void
    {
        $class->abstract = $class->abstract || $member->isAbstract();

        if ($class->overrides[0] === null && self::overrides(groups: $member->attributeGroups(), scope: $scope)) {
            $class->overrides[0] = [$member->name(), $member->span()];
        }

        foreach (strcasecmp($member->name(), '__construct') === 0 ? $member->params() : [] as $param) {
            if (!$param->isPromoted()) {
                continue;
            }

            $override = self::overrides(groups: $param->attributeGroups(), scope: $scope);

            if ($class->overrides[1] === null && $override) {
                $class->overrides[1] = [$param->name(), $param->span(), true];
            }

            $class->overrides[2] ??= self::propertyOverride(property: [$param->name(), $param->span(), $override], hooks: $param->hooks(), scope: $scope);
        }
    }

    /**
     * The `#[\Override]` of a property zend_inheritance_check_override()
     * reports first: the property's own, else its get hook's, else its
     * set hook's, whatever order the hooks are declared in.
     *
     * @param array{string, Span, bool}      $property its name, span and own `#[\Override]`
     * @param list<Decl\PropertyHookNode> $hooks
     *
     * @return array{string, ?Span, bool}|null
     */
    private static function propertyOverride(array $property, array $hooks, NameScope $scope): ?array
    {
        [$name, $span, $override] = $property;

        if ($override) {
            return [$name, $span, false];
        }

        $first = null;

        foreach ($hooks as $hook) {
            $get = $hook->hookKind() !== PropertyHookKind::Set;

            if (($first === null || $get) && self::overrides(groups: $hook->syntaxAttributeGroups(), scope: $scope)) {
                $first = ['$' . $name . '::' . ($get ? 'get' : 'set'), $hook->span(), true];
            }
        }

        return $first;
    }

    /** @param list<Decl\AttributeGroupNode> $groups */
    private static function overrides(array $groups, NameScope $scope): bool
    {
        return $groups !== [] && (self::attributes(groups: $groups, scope: $scope) & MethodShape::OVERRIDE) !== 0;
    }

    /** The tables of $class: its methods, properties (promoted ones included) and constants. */
    private function members(Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode $node, ClassShape $class, NameScope $scope): void
    {
        $context = new DefaultValue(scope: $scope, class: $class->name, parent: $class->parentName, trait: $class->is(ClassShape::TRAIT));

        foreach ($node->members() as $member) {
            if ($member instanceof Decl\MethodNode) {
                $this->method(member: $member, class: $class, context: [$scope, $context]);
            } elseif ($member instanceof Decl\PropertyNode) {
                $this->property(member: $member, class: $class, scope: $scope);
            } elseif ($member instanceof Decl\ClassConstantNode) {
                $class->constants[$member->name()] = new MemberShape(name: $member->name(), scope: $class, flags: self::modifiers($member->visibility(), final: $member->isFinal()), type: self::type(node: $member->type(), class: $class, scope: $scope), span: $member->span());
            }
        }
    }

    private function shape(Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode $node, NameScope $scope): ClassShape
    {
        $named = static fn(Node $name): string => $scope->className($name instanceof NameNode ? $name->name() : '');
        $class = match (true) {
            $node instanceof Decl\InterfaceNode => new ClassShape(name: $scope->declared($node->name()), flags: ClassShape::INTERFACE, parentName: null, interfaceNames: self::stringable(names: array_map($named, $node->extends_()), members: $node->members())),
            $node instanceof Decl\TraitNode     => new ClassShape(name: $scope->declared($node->name()), flags: ClassShape::TRAIT, parentName: null, interfaceNames: []),
            $node instanceof Decl\EnumNode      => new ClassShape(name: $scope->declared($node->name()), flags: ClassShape::ENUM | ClassShape::FINAL, parentName: null, interfaceNames: ['UnitEnum', ...array_map($named, $node->implements_())]),
            default                             => new ClassShape(
                name: $node->isAnonymous() ? $this->anonymousName(node: $node, named: $named) : $scope->declared($node->name()),
                flags: ($node->isFinal() ? ClassShape::FINAL : 0) | ($node->isAbstract() ? ClassShape::ABSTRACT : 0) | ($node->isReadonly() ? ClassShape::READ_ONLY : 0) | ($node->isAnonymous() ? ClassShape::ANONYMOUS : 0),
                parentName: $node->extends_() === null ? null : $named($node->extends_()),
                interfaceNames: self::stringable(names: array_map($named, $node->implements_()), members: $node->members()),
            ),
        };

        $class->span = $node->span();

        return $class;
    }

    /**
     * add_stringable_interface(): a class or interface that declares
     * `__toString()` implements Stringable.
     *
     * @param list<string> $names
     * @param list<Node>   $members
     *
     * @return list<string>
     */
    private static function stringable(array $names, array $members): array
    {
        foreach ($members as $member) {
            if ($member instanceof Decl\MethodNode && strcasecmp($member->name(), '__toString') === 0) {
                return \in_array(needle: 'stringable', haystack: array_map(strtolower(...), $names), strict: true) ? $names : [...$names, 'Stringable'];
            }
        }

        return $names;
    }

    /** @param array{NameScope, DefaultValue} $context */
    private function method(Decl\MethodNode $member, ClassShape $class, array $context): void
    {
        [$scope]  = $context;
        $required = 0;

        foreach ($member->params() as $i => $param) {
            if ($param->default_() === null && !$param->isVariadic()) {
                $required = $i + 1;
            }
        }

        $class->methods[strtolower($member->name())] = new MethodShape(
            name: $member->name(),
            scope: $class,
            flags: self::methodFlags(member: $member, class: $class, scope: $scope),
            params: self::params(member: $member, required: $required, context: [$class, ...$context]),
            required: $required,
            returnType: self::type(node: $member->returnType(), class: $class, scope: $scope)
                ?? (strtolower($member->name()) === '__tostring' ? new TypeShape(names: [], mask: TypeShape::STRING) : null),
            span: $member->span(),
        );

        if (strtolower($member->name()) === '__construct') {
            $this->promoted(params: $member->params(), class: $class, scope: $scope);
        }
    }

    private static function methodFlags(Decl\MethodNode $member, ClassShape $class, NameScope $scope): int
    {
        return self::modifiers($member->visibility(), final: $member->isFinal())
            | ($member->isStatic() ? MethodShape::STATIC : 0)
            | ($member->isAbstract() || $class->is(ClassShape::INTERFACE) ? MethodShape::ABSTRACT : 0)
            | ($member->returnsRef() ? MethodShape::RETURNS_REFERENCE : 0)
            | self::attributes(groups: $member->attributeGroups(), scope: $scope);
    }

    /**
     * The parameters as Zend compiles them: a `null` default makes a type
     * nullable; a default prints only after the last required parameter.
     *
     * @param array{ClassShape, NameScope, DefaultValue} $context
     *
     * @return list<ParamShape>
     */
    private static function params(Decl\MethodNode $member, int $required, array $context): array
    {
        [$class, $scope, $defaults] = $context;
        $params                     = [];

        foreach ($member->params() as $i => $param) {
            $default  = $param->default_();
            $type     = self::type(node: $param->type(), class: $class, scope: $scope);
            $params[] = new ParamShape(
                name: $param->name(),
                type: $default !== null && $type !== null ? self::implicitlyNullable(type: $type, default: $default) : $type,
                mode: $param->isByRef() ? ParamShape::BY_REFERENCE : ParamShape::BY_VALUE,
                variadic: $param->isVariadic(),
                default: $default === null || $i < $required ? null : static fn(): string => $defaults->print(node: $default, function: $member->name()),
            );
        }

        return $params;
    }

    /** @param list<Decl\ParamNode> $params */
    private function promoted(array $params, ClassShape $class, NameScope $scope): void
    {
        foreach ($params as $param) {
            if (!$param->isPromoted()) {
                continue;
            }

            $visibility = $param->visibility() ?? Visibility::Public;
            $type       = self::type(node: $param->type(), class: $class, scope: $scope);
            $flags      = self::modifiers($visibility, final: $param->isFinal())
                | PropertyDeclarations::writeVisibility(visibility: $visibility, write: $param->writeVisibility())
                | self::propertyFlags(readonly: $param->isReadonly(), groups: $param->attributeGroups(), context: [$class, $scope])
                | self::hookFlags(hooks: $param->hooks(), virtual: Decl\PropertyNode::hooksAreVirtual($param->hooks(), $param->name()));

            $class->properties[$param->name()] = new MemberShape(
                name: $param->name(),
                scope: $class,
                flags: $flags,
                type: $type,
                span: $param->span(),
                hooks: self::hooks(hooks: $param->hooks(), property: [$param->name(), $type], context: [$class, $scope]),
            );
        }
    }

    private function property(Decl\PropertyNode $member, ClassShape $class, NameScope $scope): void
    {
        $type  = self::type(node: $member->type(), class: $class, scope: $scope);
        $flags = self::modifiers($member->visibility(), final: $member->isFinal())
            | PropertyDeclarations::writeVisibility(visibility: $member->visibility(), write: $member->writeVisibility())
            | ($member->isStatic() ? MethodShape::STATIC : 0)
            | ($member->isAbstract() ? MethodShape::ABSTRACT : 0)
            | ($member->default_() !== null ? MemberShape::DEFAULT : 0)
            | self::propertyFlags(readonly: $member->isReadonly(), groups: $member->attributeGroups(), context: [$class, $scope])
            | self::hookFlags(hooks: $member->hooks(), virtual: $member->isVirtual());

        $class->properties[$member->name()] = new MemberShape(
            name: $member->name(),
            scope: $class,
            flags: $flags,
            type: $type,
            span: $member->span(),
            hooks: self::hooks(hooks: $member->hooks(), property: [$member->name(), $type], context: [$class, $scope]),
        );
    }

    /**
     * READ_ONLY, also in a readonly class, and OVERRIDE.
     *
     * @param list<Decl\AttributeGroupNode> $groups
     * @param array{ClassShape, NameScope}  $context
     */
    private static function propertyFlags(bool $readonly, array $groups, array $context): int
    {
        [$class, $scope] = $context;

        return ($readonly || $class->is(ClassShape::READ_ONLY) ? MemberShape::READ_ONLY : 0)
            | ((self::attributes(groups: $groups, scope: $scope) & MethodShape::OVERRIDE) !== 0 ? MemberShape::OVERRIDE : 0);
    }

    /**
     * zend_verify_property_hook_variance(): a set hook of a property, or of
     * a constructor's promoted one, whose parameter type Zend cannot
     * compare with the property type yet keeps the class from being linked
     * while it compiles.
     */
    private function pendingSetCheck(Node $member, ClassShape $class, NameScope $scope): bool
    {
        $properties = match (true) {
            $member instanceof Decl\PropertyNode => [$member],
            $member instanceof Decl\MethodNode   => $member->params(),
            default                              => [],
        };

        foreach ($properties as $property) {
            if (($this->hookParameterVariance(property: $property, class: $class, scope: $scope)[0] ?? null) === InheritanceStatus::Unresolved) {
                return true;
            }
        }

        return false;
    }

    /**
     * The set hook of $property, when it and the property are typed:
     * whether the parameter's type accepts the property's, as the classes
     * in the table decide it. A second set hook is an error Zend reports
     * before it reaches this one's type (PropertyDeclarationRules).
     *
     * @return array{InheritanceStatus, Decl\PropertyHookNode, Decl\ParamNode}|null
     */
    private function hookParameterVariance(Decl\PropertyNode|Decl\ParamNode $property, ClassShape $class, NameScope $scope): ?array
    {
        foreach ($property->hooks() as $hook) {
            if ($hook->hookKind() !== PropertyHookKind::Set) {
                continue;
            }

            $param = $hook->param();
            $type  = self::type(node: $property->type(), class: $class, scope: $scope);
            $value = $param === null ? null : self::type(node: $param->type(), class: $class, scope: $scope);

            return $param === null || $type === null || $value === null ? null
                : [(new Variance(classes: $this->classes, closures: $this->version !== PhpVersion::Php84))->covariant(feScope: $class, fe: $type, protoScope: $class, proto: $value), $hook, $param];
        }

        return null;
    }

    /** @param list<Decl\PropertyHookNode> $hooks */
    private static function hookFlags(array $hooks, bool $virtual): int
    {
        $flags = $virtual ? MemberShape::VIRTUAL : 0;

        foreach ($hooks as $hook) {
            $flags |= ($hook->hookKind() === PropertyHookKind::Set ? MemberShape::SET_HOOK : MemberShape::GET_HOOK)
                | ($hook->body() === null ? MemberShape::ABSTRACT_HOOK : 0)
                | ($hook->hookKind() === PropertyHookKind::GetByRef ? MemberShape::GET_BY_REFERENCE : 0);
        }

        return $flags;
    }

    /**
     * The hooks as the methods zend_compile_property_hooks() makes of
     * them: `$p::get()` returns the property type, `$p::set()` takes it
     * (or the type its parameter declares) and returns void.
     *
     * @param list<Decl\PropertyHookNode>     $hooks
     * @param array{string, ?TypeShape}        $property
     * @param array{ClassShape, NameScope}     $context
     *
     * @return array<string, MethodShape>
     */
    private static function hooks(array $hooks, array $property, array $context): array
    {
        $methods = [];

        foreach ($hooks as $hook) {
            $kind           = $hook->hookKind() === PropertyHookKind::Set ? 'set' : 'get';
            $methods[$kind] = self::hook(hook: $hook, property: $property, context: $context);
        }

        return $methods;
    }

    /**
     * @param array{string, ?TypeShape}    $property
     * @param array{ClassShape, NameScope} $context
     */
    private static function hook(Decl\PropertyHookNode $hook, array $property, array $context): MethodShape
    {
        [$name, $type]   = $property;
        [$class, $scope] = $context;
        $get             = $hook->hookKind() !== PropertyHookKind::Set;
        $param           = $hook->param();
        $declared        = $param === null ? null : self::type(node: $param->type(), class: $class, scope: $scope);

        return new MethodShape(
            name: '$' . $name . '::' . ($get ? 'get' : 'set'),
            scope: $class,
            flags: self::hookMethodFlags($hook) | (self::overrides(groups: $hook->syntaxAttributeGroups(), scope: $scope) ? MethodShape::OVERRIDE : 0),
            params: $get ? [] : [new ParamShape(name: $param?->name() ?? 'value', type: $declared ?? $type, mode: ParamShape::BY_VALUE, variadic: false, default: null)],
            required: $get ? 0 : 1,
            returnType: $get ? $type : new TypeShape(names: [], mask: TypeShape::VOID),
            span: $hook->span(),
        );
    }

    /** A hook's flags as a method: final, abstract without a body, by reference for `&get`. */
    private static function hookMethodFlags(Decl\PropertyHookNode $hook): int
    {
        return ($hook->isFinal() ? MethodShape::FINAL : 0) | ($hook->body() === null ? MethodShape::ABSTRACT : 0)
            | ($hook->hookKind() === PropertyHookKind::GetByRef ? MethodShape::RETURNS_REFERENCE : 0);
    }

    private static function modifiers(Visibility $visibility, bool $final): int
    {
        return ($final ? MethodShape::FINAL : 0) | MethodShape::ofVisibility($visibility);
    }

    /**
     * `#[\Override]` and `#[\ReturnTypeWillChange]`, by the names Zend resolves.
     *
     * @param list<Decl\AttributeGroupNode> $groups
     */
    private static function attributes(array $groups, NameScope $scope): int
    {
        $flags = 0;

        foreach ($groups as $group) {
            foreach ($group->attributes() as $attribute) {
                $flags |= match (strtolower($scope->className($attribute->name()))) {
                    'override'             => MethodShape::OVERRIDE,
                    'returntypewillchange' => MethodShape::RETURN_TYPE_WILL_CHANGE,
                    default                => 0,
                };
            }
        }

        return $flags;
    }

    /** The type $node declares, as Zend compiles it in $class. */
    private static function type(?Node $node, ClassShape $class, NameScope $scope): ?TypeShape
    {
        return TypeShape::fromNode(node: $node, resolve: static fn(string $name): string => match (strtolower($name)) {
            'self'   => $class->name,
            'parent' => $class->parentName ?? $name,
            default  => $scope->className($name),
        });
    }

    /** zend_compile_params(): a typed parameter whose default is `null` also accepts null. */
    private static function implicitlyNullable(TypeShape $type, Node $default): TypeShape
    {
        $null = $default instanceof NameNode
            ? strtolower(ltrim($default->name(), '\\')) === 'null'
            : $default instanceof \KaririCode\Parser\Core\AST\Expr\LiteralNode && $default->literalKind() === \KaririCode\Parser\Enum\TokenKind::KwNull;

        if (!$null || $type->allows(TypeShape::NULL)) {
            return $type;
        }

        return new TypeShape(names: $type->names, mask: $type->mask | TypeShape::NULL, intersection: $type->intersection);
    }
}
