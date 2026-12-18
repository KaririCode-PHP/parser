<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\ValueObject\Span;

/**
 * What Zend checks when it makes a class inherit from its parent, in its
 * order: the parent's kind, each inherited property (final, static,
 * readonly, set and get visibility, final hooks, type), each constant
 * (final, visibility, type), each method (final, static, abstract,
 * visibility, signature, a tentative return type only deprecating), the
 * abstract methods and hooks left, and `#[\Override]` on members that
 * override nothing. The first error stops the class, as it stops Zend.
 *
 * Preconditions: the child's tables hold its own members only; inherit()
 * fills them with the inherited ones in Zend's order.
 * Thread-safety: not thread-safe; reports to one bag.
 * Side effects: reports errors (INCOMPATIBLE_INHERITANCE) and deprecations
 * (DEPRECATED_SYNTAX).
 * Example: $inheritance->inherit(class: $class, parent: $parent, checked: false)
 * References: ADR-018; Zend/zend_inheritance.c, zend_do_inheritance_ex(),
 * do_inherit_property(), inherit_property_hook(), do_inherit_constant_check(),
 * do_inheritance_check_on_method(), emit_incompatible_method_error(),
 * zend_verify_abstract_class(), zend_inheritance_check_override()
 * (php-src 8.4–8.6).
 *
 * @internal
 */
final readonly class Inheritance
{
    private const string DEPRECATION = 'Return type of %s should either be compatible with %s, or the #[\ReturnTypeWillChange] attribute should be used to temporarily suppress the notice';

    public function __construct(
        private DiagnosticBag $bag,
        private Variance $variance,
        private PhpVersion $version,
    ) {}

    /**
     * zend_do_inheritance_ex() and what zend_try_early_bind() runs after
     * it. The checks of the methods run unless zend_can_early_bind() found
     * nothing to report ($checked).
     */
    public function inherit(ClassShape $class, ClassShape $parent, bool $checked): void
    {
        $error = $this->parentError(class: $class, parent: $parent) ?? $this->memberError(class: $class, parent: $parent);

        if ($error !== null) {
            $this->reportError(error: $error, class: $class);

            return;
        }

        $methods = $this->methods(class: $class, parent: $parent, checked: $checked);

        if ($methods === null) {
            return;
        }

        $class->interfaces = $parent->interfaces;

        if ($parent->is(ClassShape::ENUM)) {
            // PHP 8.4: zend_do_inherit_interfaces() runs the handler of the
            // enum interface the parent names last.
            $this->report(message: 'Non-enum class ' . Declaration::scope($class) . ' cannot implement interface ' . (isset($parent->interfaces['backedenum']) ? 'BackedEnum' : 'UnitEnum'), span: $class->span);

            return;
        }

        if ($class->is(ClassShape::ABSTRACT) || !$this->needsAbstractCheck($class, $parent) || $this->checkAbstract($class)) {
            $this->checkOverrides(class: $class, parent: $parent, overridden: $methods);
        }
    }

    /** Propagates abstract-member presence from parent to child; false skips the full member scan. */
    private function needsAbstractCheck(ClassShape $class, ClassShape $parent): bool
    {
        return $class->abstract = $class->abstract || $parent->abstract || $parent->is(ClassShape::ABSTRACT);
    }

    /**
     * do_inheritance_check_on_method(): the verdict on $child overriding
     * $parent and its message, when it has one. Without $check only the
     * exemptions apply: a private parent method that is not abstract, and
     * a constructor whose prototype is not abstract.
     *
     * @return array{InheritanceStatus, ?string}
     */
    public function compare(MethodShape $child, MethodShape $parent, bool $check): array
    {
        if (self::exempt($parent)) {
            return [InheritanceStatus::Success, null];
        }

        $error = $check ? self::modifierError(child: $child, parent: $parent) : null;

        if ($error !== null) {
            return [InheritanceStatus::Error, $error];
        }

        // A constructor is checked against its prototype, and only when abstract.
        $target = $parent->isConstructor() ? ($parent->prototype ?? $parent) : $parent;

        if (!$check || ($parent->isConstructor() && !$target->is(MethodShape::ABSTRACT))) {
            return [InheritanceStatus::Success, null];
        }

        $visibility = self::visibilityError(child: $child, parent: $parent, scope: $target->scope);

        return $visibility === null ? $this->signature(child: $child, parent: $target) : [InheritanceStatus::Error, $visibility];
    }

    /** A private parent method that is neither abstract nor a constructor binds nothing. */
    private static function exempt(MethodShape $parent): bool
    {
        return ($parent->flags & (MethodShape::PRIVATE | MethodShape::ABSTRACT)) === MethodShape::PRIVATE && !$parent->isConstructor();
    }

    /**
     * A method that narrows the visibility of the one it overrides; the
     * message names $scope, the prototype's class for a constructor.
     */
    private static function visibilityError(MethodShape $child, MethodShape $parent, ClassShape $scope): ?string
    {
        if ($child->visibilityRank() <= $parent->visibilityRank()) {
            return null;
        }

        return \sprintf(
            'Access level to %s::%s() must be %s (as in class %s)%s',
            Declaration::scope($child->scope),
            $child->name,
            $parent->visibility(),
            Declaration::scope($scope),
            $parent->visibilityRank() === 1 ? '' : ' or weaker',
        );
    }

    /**
     * zend_inheritance_check_override(): `#[\Override]` on a method, a
     * property hook or, from PHP 8.5, a property that overrides nothing.
     * Traits are checked where they are used. On PHP 8.4 no class with
     * `#[\Override]` on a property links (CompileTimeLinker::compiled()).
     *
     * @param array{array<string, true>, array<string, true>} $overridden the methods and properties that override
     */
    private function checkOverrides(ClassShape $class, ClassShape $parent, array $overridden): void
    {
        if ($class->is(ClassShape::TRAIT)) {
            return;
        }

        [$methods, $properties] = $overridden;
        $error                  = $class->overrides[0] === null ? null : self::methodOverride(class: $class, overridden: $methods);

        if ($error === null && $class->overrides[2] !== null) {
            $error = self::propertyOverride(class: $class, parent: $parent, overridden: $properties);
        }

        if ($error !== null) {
            $this->report(message: $error[0], span: $error[1]);
        }
    }

    /**
     * zend_inheritance_check_override() on a class linked without a parent:
     * any `#[\Override]` overrides nothing.
     */
    public function checkOwnOverrides(ClassShape $class): void
    {
        [$method, , $property] = $class->overrides;
        $name                  = Declaration::scope($class);

        if ($class->is(ClassShape::TRAIT)) {
            return;
        }

        if ($method !== null) {
            $this->report(message: "{$name}::{$method[0]}() has #[\\Override] attribute, but no matching parent method exists", span: $method[1]);
        } elseif ($property !== null) {
            $this->report(message: $property[2] ? self::hookMessage($name, $property[0]) : "{$name}::\${$property[0]} has #[\\Override] attribute, but no matching parent property exists", span: $property[1]);
        }
    }

    /**
     * @param array<string, true> $overridden
     *
     * @return array{string, ?Span}|null
     */
    private static function methodOverride(ClassShape $class, array $overridden): ?array
    {
        foreach ($class->methods as $key => $method) {
            if ($method->scope === $class && $method->is(MethodShape::OVERRIDE) && !isset($overridden[$key])) {
                return [Declaration::scope($class) . "::{$method->name}() has #[\\Override] attribute, but no matching parent method exists", $method->span];
            }
        }

        return null;
    }

    /**
     * The properties $class declares, in order: one with `#[\Override]`
     * that overrides nothing, then its hooks (hookOverride()).
     *
     * @param array<string, true> $overridden
     *
     * @return array{string, ?Span}|null
     */
    private static function propertyOverride(ClassShape $class, ClassShape $parent, array $overridden): ?array
    {
        foreach ($class->properties as $key => $property) {
            if ($property->scope !== $class) {
                continue;
            }

            if ($property->is(MemberShape::OVERRIDE) && !isset($overridden[$key])) {
                return [Declaration::scope($class) . "::\${$property->name} has #[\\Override] attribute, but no matching parent property exists", $property->span];
            }

            $error = self::hookOverride(property: $property, parent: $parent->properties[$key] ?? null);

            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /**
     * The get, then the set hook $property declares with `#[\Override]`
     * that overrides nothing: $parent, the parent's property of its name,
     * is absent or private, or lacks the hook's operation
     * (inherit_property_hook()). A hook it took from $parent is one $parent
     * has, so it overrides.
     *
     * @return array{string, ?Span}|null
     */
    private static function hookOverride(MemberShape $property, ?MemberShape $parent): ?array
    {
        if ($parent !== null && $parent->is(MethodShape::PRIVATE)) {
            $parent = null;
        }

        foreach (['get', 'set'] as $kind) {
            $hook = $property->hooks[$kind] ?? null;

            if ($hook !== null && $hook->is(MethodShape::OVERRIDE) && ($parent === null || !PropertyDeclarations::hasOperation(property: $parent, kind: $kind))) {
                return [self::hookMessage(Declaration::scope($hook->scope), $hook->name), $hook->span];
            }
        }

        return null;
    }

    /** A hook's `#[\Override]` names it as a method: `C::$p::get()`. */
    private static function hookMessage(string $class, string $hook): string
    {
        return "{$class}::{$hook}() has #[\\Override] attribute, but no matching parent method exists";
    }

    // ── Parent, properties and constants ─────────────────────────────────

    /**
     * The checks of zend_do_inheritance_ex() on the parent itself; PHP 8.4
     * lets an enum through, which its interfaces then refuse.
     *
     * @return array{string, ?Span}|null
     */
    private function parentError(ClassShape $class, ClassShape $parent): ?array
    {
        $name    = Declaration::scope($class);
        $message = match (true) {
            $parent->is(ClassShape::ENUM)      => $this->version === PhpVersion::Php84 ? null : "Class {$name} cannot extend enum {$parent->name}",
            $parent->is(ClassShape::FINAL)     => "Class {$name} cannot extend final class {$parent->name}",
            $parent->is(ClassShape::INTERFACE) => "Class {$name} cannot extend interface {$parent->name}",
            $parent->is(ClassShape::TRAIT)     => "Class {$name} cannot extend trait {$parent->name}",
            $class->is(ClassShape::READ_ONLY) !== $parent->is(ClassShape::READ_ONLY) => \sprintf(
                '%s class %s cannot extend %s class %s',
                $class->is(ClassShape::READ_ONLY) ? 'Readonly' : 'Non-readonly',
                $name,
                $parent->is(ClassShape::READ_ONLY) ? 'readonly' : 'non-readonly',
                $parent->name,
            ),
            default => null,
        };

        return $message === null ? null : [$message, null];
    }

    /**
     * do_inherit_property() for each property of the parent: the checks on
     * a redeclared one, the parent's appended otherwise.
     *
     * @return array{string, ?Span}|null
     */
    private function properties(ClassShape $class, ClassShape $parent): ?array
    {
        // With no redeclarations, PHP copy-on-write shares the ordered table.
        if ($class->properties === []) {
            $class->properties = $parent->properties;

            return null;
        }

        $own = $class->properties;

        foreach ($parent->properties as $key => $property) {
            $child = $own[$key] ?? null;

            if ($child === null) {
                $class->properties[$key] = $property;

                continue;
            }

            $error = $this->propertyError(child: $child, parent: $property);

            if ($error !== null) {
                return [$error, $child->span];
            }

            if (!$property->is(MethodShape::PRIVATE)) {
                $class->overriddenProperties[$key] = true;
                $class->properties[$key]           = PropertyDeclarations::inherit(property: $child, parent: $property);
            }
        }

        return null;
    }

    /**
     * The properties, then the hooked properties as linked, then the
     * constants, as zend_do_inheritance_ex() inherits them.
     *
     * @return array{0: string, 1: ?Span, 2?: int}|null the message, where, and a code other than 9819
     */
    private function memberError(ClassShape $class, ClassShape $parent): ?array
    {
        $ownPropertyKeys = $class->properties === [] ? [] : \array_keys($class->properties);

        return $this->properties(class: $class, parent: $parent)
            ?? $this->hooked($class, $ownPropertyKeys)
            ?? $this->constants(class: $class, parent: $parent);
    }

    /**
     * zend_verify_hooked_property() on the properties $class declares that
     * have hooks once inherited. Their keys are those of its own table
     * before it inherits, whose properties are of its scope, as is a
     * property that overrides once inherited (PropertyDeclarations::inherit()).
     *
     * @param list<string> $ownKeys
     *
     * @return array{string, ?Span, int}|null
     */
    private function hooked(ClassShape $class, array $ownKeys): ?array
    {
        foreach ($ownKeys as $key) {
            $property = $class->properties[$key];
            $error    = $property->is(MemberShape::GET_HOOK | MemberShape::SET_HOOK)
                ? PropertyDeclarations::hooked(flags: $property->flags, owner: [Declaration::scope($class), $property->name], version: $this->version)
                : null;

            if ($error !== null) {
                return [$error[0], $property->span, $error[1]];
            }
        }

        return null;
    }

    private function propertyError(MemberShape $child, MemberShape $parent): ?string
    {
        if ($parent->is(MethodShape::FINAL)) {
            return 'Cannot override final property ' . Declaration::scope($parent->scope) . '::$' . $parent->name;
        }

        if ($parent->is(MethodShape::PRIVATE)) {
            return null;
        }

        return self::redeclarationError(child: $child, parent: $parent)
            ?? self::writeAccessError(child: $child, parent: $parent)
            ?? self::accessError(child: $child, parent: $parent)
            ?? $this->hookError(child: $child, parent: $parent)
            ?? $this->propertyTypeError(child: $child, parent: $parent);
    }

    /** A property redeclared static or not, readonly or not. */
    private static function redeclarationError(MemberShape $child, MemberShape $parent): ?string
    {
        $from = Declaration::scope($parent->scope) . '::$' . $parent->name;
        $to   = Declaration::scope($child->scope) . '::$' . $child->name;

        return match (true) {
            $child->is(MethodShape::STATIC) !== $parent->is(MethodShape::STATIC) => \sprintf(
                'Cannot redeclare %s%s as %s%s',
                $parent->is(MethodShape::STATIC) ? 'static ' : 'non static ',
                $from,
                $child->is(MethodShape::STATIC) ? 'static ' : 'non static ',
                $to,
            ),
            $child->is(MemberShape::READ_ONLY) !== $parent->is(MemberShape::READ_ONLY) && !$parent->is(MethodShape::ABSTRACT) => \sprintf(
                'Cannot redeclare %s property %s as %s %s',
                $parent->is(MemberShape::READ_ONLY) ? 'readonly' : 'non-readonly',
                $from,
                $child->is(MemberShape::READ_ONLY) ? 'readonly' : 'non-readonly',
                $to,
            ),
            default => null,
        };
    }

    /**
     * A set visibility stricter than the parent's, or than its visibility
     * when it has none; a parent with only a get hook has no set access.
     * A set rank is 0, 2 or 4 (writeRank()) and a visibility rank at least
     * 1: a child without a set visibility (0) narrows nothing, and no child
     * narrows a private(set) parent (4), which is final besides.
     */
    private static function writeAccessError(MemberShape $child, MemberShape $parent): ?string
    {
        $childSet  = $child->writeRank();
        $parentSet = $parent->writeRank();
        $getOnly   = $parent->is(MemberShape::VIRTUAL) && $parent->is(MemberShape::GET_HOOK) && !$parent->is(MemberShape::SET_HOOK);

        if ($getOnly || $childSet <= ($parentSet === 0 ? $parent->visibilityRank() : $parentSet)) {
            return null;
        }

        return \sprintf(
            'Set access level of %s::$%s must be %s (as in class %s)%s',
            Declaration::scope($child->scope),
            $child->name,
            $parentSet === 0 ? 'omitted' : 'protected(set)',
            Declaration::scope($parent->scope),
            $parentSet === 0 ? '' : ' or weaker',
        );
    }

    private static function accessError(MemberShape $child, MemberShape $parent): ?string
    {
        if ($child->visibilityRank() <= $parent->visibilityRank()) {
            return null;
        }

        return \sprintf(
            'Access level to %s::$%s must be %s (as in class %s)%s',
            Declaration::scope($child->scope),
            $child->name,
            MethodShape::nameOf($parent->visibilityRank()),
            Declaration::scope($parent->scope),
            $parent->visibilityRank() === 1 ? '' : ' or weaker',
        );
    }

    /**
     * inherit_property_hook(): a hook the child redeclares, against the
     * parent's: not final, then checked as a method.
     */
    private function hookError(MemberShape $child, MemberShape $parent): ?string
    {
        foreach ($parent->hooks as $kind => $hook) {
            $own = $child->hooks[$kind] ?? null;

            if ($own === null) {
                continue;
            }

            if ($hook->is(MethodShape::FINAL)) {
                return 'Cannot override final property hook ' . Declaration::scope($hook->scope) . "::{$hook->name}()";
            }

            [$status, $message] = $this->compare(child: $own, parent: $hook, check: true);

            if ($status === InheritanceStatus::Error) {
                return $message;
            }
        }

        return null;
    }

    /** verify_property_type_compatibility(), and a type the parent leaves out. */
    private function propertyTypeError(MemberShape $child, MemberShape $parent): ?string
    {
        $class = Declaration::scope($child->scope);

        if ($parent->type === null) {
            if ($child->type === null) {
                return null;
            }

            return $this->version === PhpVersion::Php84
                ? "Type of {$class}::\${$child->name} must not be defined (as in class " . Declaration::scope($parent->scope) . ')'
                : "Type of {$class}::\${$child->name} must be omitted to match the parent definition in class " . Declaration::scope($parent->scope);
        }

        if ($this->variance->propertyTypes(child: $child, parent: $parent) !== InheritanceStatus::Error) {
            return null;
        }

        return \sprintf(
            'Type of %s::$%s must be %s%s (as in class %s)',
            $class,
            $child->name,
            match ($parent->variance()) {
                1       => 'subtype of ',
                -1      => 'supertype of ',
                default => '',
            },
            $parent->type->toString(),
            Declaration::scope($parent->scope),
        );
    }

    /**
     * do_inherit_class_constant() for each constant of the parent: the
     * checks on a redeclared one; a public or protected one appended.
     *
     * @return array{string, ?Span}|null
     */
    private function constants(ClassShape $class, ClassShape $parent): ?array
    {
        $own = $class->constants;

        foreach ($parent->constants as $key => $constant) {
            $child = $own[$key] ?? null;

            if ($child === null) {
                if (!$constant->is(MethodShape::PRIVATE)) {
                    $class->constants[$key] = $constant;
                }

                continue;
            }

            $error = $this->constantError(child: $child, parent: $constant);

            if ($error !== null) {
                return [$error, $child->span];
            }
        }

        return null;
    }

    private function constantError(MemberShape $child, MemberShape $parent): ?string
    {
        $class = Declaration::scope($child->scope);
        $from  = Declaration::scope($parent->scope);

        if ($parent->is(MethodShape::FINAL)) {
            return "{$class}::{$child->name} cannot override final constant {$from}::{$parent->name}";
        }

        if ($child->visibilityRank() > $parent->visibilityRank()) {
            return \sprintf(
                'Access level to %s::%s must be %s (as in %s %s)%s',
                $class,
                $child->name,
                MethodShape::nameOf($parent->visibilityRank()),
                strtolower($parent->scope->kind()),
                $from,
                $parent->visibilityRank() === 1 ? '' : ' or weaker',
            );
        }

        if ($parent->type === null || $parent->is(MethodShape::PRIVATE) || $this->variance->constantTypes(child: $child, parent: $parent) !== InheritanceStatus::Error) {
            return null;
        }

        return "Type of {$class}::{$child->name} must be compatible with {$from}::{$parent->name} of type {$parent->type->toString()}";
    }

    // ── Methods ──────────────────────────────────────────────────────────

    /**
     * do_inherit_method() for each method of the parent's function table.
     *
     * @return array{array<string, true>, array<string, true>}|null the methods and properties
     *                                                              that override, null after an error
     */
    private function methods(ClassShape $class, ClassShape $parent, bool $checked): ?array
    {
        if ($class->methods === []) {
            $class->methods = $parent->methods;

            return [[], $class->overriddenProperties];
        }

        $overridden = [];

        foreach ($parent->methods as $key => $method) {
            $own = $class->methods[$key] ?? null;

            if ($own === null) {
                $class->methods[$key] = $method;

                continue;
            }

            if (!$this->override(child: $own, parent: $method, check: !$checked)) {
                return null;
            }

            $prototype = $method->overridePrototype();

            if ($prototype !== null) {
                $class->methods[$key] = $own->withPrototype($prototype);
                $overridden[$key]     = true;
            }
        }

        return [$overridden, $class->overriddenProperties];
    }

    /** One override, reported; false on an error, which stops the class. */
    private function override(MethodShape $child, MethodShape $parent, bool $check): bool
    {
        [$status, $message] = $this->compare(child: $child, parent: $parent, check: $check);

        if ($status === InheritanceStatus::Error) {
            $this->report(message: (string) $message, span: $child->span);

            return false;
        }

        if ($status === InheritanceStatus::Warning && $message !== null) {
            $this->bag->warning(code: DiagnosticCode::DEPRECATED_SYNTAX, pass: PassKind::TypeCheck, message: $message, span: $child->span ?? Span::zero());
        }

        return true;
    }

    /**
     * zend_do_perform_implementation_check() and its message: an error,
     * or, for a tentative return type, a deprecation that
     * `#[\ReturnTypeWillChange]` silences.
     *
     * @return array{InheritanceStatus, ?string}
     */
    private function signature(MethodShape $child, MethodShape $parent): array
    {
        $status = $this->variance->implementation(child: $child, parent: $parent);

        return match ($status) {
            InheritanceStatus::Error   => [$status, 'Declaration of ' . Declaration::of($child, $this->version) . ' must be compatible with ' . Declaration::of($parent, $this->version)],
            InheritanceStatus::Warning => [$status, $child->is(MethodShape::RETURN_TYPE_WILL_CHANGE) ? null : \sprintf(self::DEPRECATION, Declaration::of($child, $this->version), Declaration::of($parent, $this->version))],
            default                    => [$status, null],
        };
    }

    /** The final, static and abstract rules of do_inheritance_check_on_method(), in order. */
    private static function modifierError(MethodShape $child, MethodShape $parent): ?string
    {
        $where = Declaration::scope($parent->scope) . '::' . $child->name . '()';
        $in    = Declaration::scope($child->scope);

        return match (true) {
            $parent->is(MethodShape::FINAL)                                          => "Cannot override final method {$where}",
            $child->is(MethodShape::STATIC) && !$parent->is(MethodShape::STATIC)     => "Cannot make non static method {$where} static in class {$in}",
            !$child->is(MethodShape::STATIC) && $parent->is(MethodShape::STATIC)     => "Cannot make static method {$where} non static in class {$in}",
            $child->is(MethodShape::ABSTRACT) && !$parent->is(MethodShape::ABSTRACT) => "Cannot make non abstract method {$where} abstract in class {$in}",
            default                                                                  => null,
        };
    }

    // ── What is left ─────────────────────────────────────────────────────

    /**
     * zend_verify_abstract_class() as zend_compile_class_decl() runs it on
     * a class that is not abstract (nor an interface or a trait) but
     * declares abstract methods (before PHP 8.5, which rejects them as it
     * reads them) or abstract property hooks; false when it reports. The
     * caller rules those kinds out (CompileTimeLinker::compiled()).
     */
    public function verifyOwnAbstract(ClassShape $class): bool
    {
        return $this->checkAbstract($class);
    }

    /**
     * zend_verify_abstract_class(): a class that is not abstract keeps
     * abstract methods or abstract property hooks; false when it does.
     * An enum, which cannot be abstract, must implement them.
     */
    private function checkAbstract(ClassShape $class): bool
    {
        $abstract = self::abstractMembers($class);

        if ($abstract === []) {
            return true;
        }

        $count  = \count($abstract);
        $plural = $count > 1 ? 's' : '';
        $shown  = implode(', ', \array_slice(array: $abstract, offset: 0, length: 3)) . ($count > 3 ? ', ...' : '');

        $this->report(
            message: $class->is(ClassShape::ENUM)
                ? \sprintf('Enum %s must implement %d abstract private method%s (%s)', Declaration::scope($class), $count, $plural, $shown)
                : \sprintf(
                    '%s %s contains %d abstract method%s and must therefore be declared abstract or implement the remaining method%s (%s)',
                    $class->kind(),
                    Declaration::scope($class),
                    $count,
                    $plural,
                    $this->version === PhpVersion::Php84 ? 's' : $plural,
                    $shown,
                ),
            span: $class->span,
        );

        return false;
    }

    /** @return list<string> the abstract methods, then the abstract property hooks, as `Scope::name` */
    private static function abstractMembers(ClassShape $class): array
    {
        $abstract = [];

        foreach ($class->methods as $method) {
            if ($method->is(MethodShape::ABSTRACT)) {
                $abstract[] = Declaration::scope($method->scope) . '::' . $method->name;
            }
        }

        foreach ($class->properties as $property) {
            foreach ($property->hooks as $hook) {
                if ($hook->is(MethodShape::ABSTRACT)) {
                    $abstract[] = Declaration::scope($hook->scope) . '::' . $hook->name;
                }
            }
        }

        return $abstract;
    }

    private function report(string $message, ?Span $span, int $code = DiagnosticCode::INCOMPATIBLE_INHERITANCE): void
    {
        $this->bag->error(code: $code, pass: PassKind::TypeCheck, message: $message, span: $span ?? Span::zero());
    }

    /**
     * An error that stops $class: where its member is, else on the class;
     * 9819 unless it names another code (PropertyDeclarations::hooked()).
     *
     * @param array{0: string, 1: ?Span, 2?: int} $error
     */
    private function reportError(array $error, ClassShape $class): void
    {
        $this->report(message: $error[0], span: $error[1] ?? $class->span, code: $error[2] ?? DiagnosticCode::INCOMPATIBLE_INHERITANCE);
    }
}
