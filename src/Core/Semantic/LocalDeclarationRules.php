<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\CatchNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\Visibility;

/**
 * Checks locally provable PHP declaration, member-modifier, parameter and argument rules.
 *
 * Preconditions: a parsed AST node with enclosing interface/readonly-class flags and target version.
 * Thread-safety: stateless.
 * Side effects: emits diagnostics to the bag without mutating the AST.
 * Example: LocalDeclarationRules::checkOwner(node: $node, scope: new LocalDeclarationScope(class: 'C', flags: 0, version: PhpVersion::Php84), bag: $bag).
 * References: SPEC-001 (9821-9823, 9828); Zend/zend_compile.c (PHP 8.4-8.6).
 *
 * @internal
 */
final class LocalDeclarationRules
{
    public const int IN_INTERFACE = 1;
    public const int IN_READONLY_CLASS = 2;
    public const int IN_ENUM = 4;

    /** zend_declare_typed_class_constant(): `class` names a class, not a constant. */
    private const string RESERVED_CONSTANT = "A class constant must not be called 'class'; it is reserved for class name fetching";

    private const array AUTO_GLOBALS = [
        'GLOBALS' => true, '_SERVER' => true, '_GET' => true, '_POST' => true,
        '_FILES' => true, '_COOKIE' => true, '_SESSION' => true, '_REQUEST' => true, '_ENV' => true,
    ];

    public static function checkOwner(Node $node, LocalDeclarationScope $scope, DiagnosticBag $bag): void
    {
        if ($node instanceof Decl\EnumNode) {
            self::checkEnum(enum: $node, name: $scope->class, bag: $bag);
        } elseif ($node instanceof Decl\ClassNode || $node instanceof Decl\InterfaceNode || $node instanceof Decl\TraitNode) {
            self::checkClassLike(owner: $node, name: $scope->class, bag: $bag);
        } elseif ($node instanceof Decl\MethodNode || $node instanceof Decl\FunctionNode || $node instanceof Expr\ClosureNode || $node instanceof Expr\ArrowFunctionNode) {
            self::checkCallable(owner: $node, scope: $scope, bag: $bag);
        } else {
            self::checkLeafOwner(node: $node, scope: $scope, bag: $bag);
        }
    }

    /**
     * The rules Zend applies to a member after its value: a readonly
     * property's (zend_compile_prop_decl()), an interface constant's
     * visibility (zend_declare_typed_class_constant()). checkOwner() runs
     * before the value's rules (ConstantExpressionRules); a member it
     * reports is not checked again, as Zend stops at its first error.
     */
    public static function checkValue(Decl\PropertyNode|Decl\ClassConstantNode $node, LocalDeclarationScope $scope, DiagnosticBag $bag): void
    {
        if ($node instanceof Decl\ClassConstantNode) {
            $message = self::interfaceConstantViolation(constant: $node, scope: $scope)
                ?? (strtolower($node->name()) === 'class' ? self::RESERVED_CONSTANT : null);
        } elseif (self::structurePropertyViolation(property: $node, inInterface: ($scope->flags & self::IN_INTERFACE) !== 0, version: $scope->version) === null) {
            $message = self::readonlyPropertyViolation(property: $node, inReadonlyClass: ($scope->flags & self::IN_READONLY_CLASS) !== 0, version: $scope->version, where: "{$scope->class}::\${$node->name()}");
        } else {
            $message = null;
        }

        if ($message !== null) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_MEMBER_MODIFIER, message: $message);
        }
    }

    private static function checkLeafOwner(Node $node, LocalDeclarationScope $scope, DiagnosticBag $bag): void
    {
        if ($node instanceof Decl\PropertyHookNode && $node->param() !== null) {
            self::checkSingleParam(param: $node->param(), owner: $node, scope: $scope, bag: $bag);
        } elseif ($node instanceof Decl\PropertyNode) {
            self::checkProperty(property: $node, scope: $scope, bag: $bag);
        } elseif ($node instanceof Decl\ClassConstantNode) {
            self::checkClassConstant(constant: $node, scope: $scope, bag: $bag);
        } elseif ($node instanceof Decl\TraitUseNode) {
            self::checkTraitAliases(use: $node, bag: $bag);
        } elseif ($node instanceof CatchNode && $node->variable() === '$this') {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_PARAMETER_NAME, message: 'Cannot re-assign $this');
        } elseif (self::hasCallArguments($node)) {
            self::checkArguments(arguments: $node->arguments(), bag: $bag, attribute: $node instanceof Decl\AttributeNode);
        }
    }

    /** zend_compile_use_trait() in an interface: the first trait, as written. */
    public static function interfaceTraitError(Decl\TraitUseNode $use, string $interface): string
    {
        $trait = $use->traits()[0] ?? null;
        $name = $trait instanceof Expr\NameNode ? ltrim($trait->name(), '\\') : '';

        return "Cannot use traits inside of interfaces. {$name} is used in {$interface}";
    }

    /** zend_check_trait_alias_modifiers(): an alias cannot make a method static or abstract. */
    private static function checkTraitAliases(Decl\TraitUseNode $use, DiagnosticBag $bag): void
    {
        foreach ($use->adaptations() as $adaptation) {
            $modifier = $adaptation instanceof Decl\TraitAliasNode ? $adaptation->modifier() : null;

            if ($modifier === 'static' || $modifier === 'abstract') {
                self::error(bag: $bag, node: $adaptation, code: DiagnosticCode::INVALID_MEMBER_MODIFIER, message: "Cannot use \"{$modifier}\" as method modifier in trait alias");

                return;
            }
        }
    }

    /**
     * @phpstan-assert-if-true Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode|Expr\NewNode|Decl\AttributeNode $node
     * @psalm-assert-if-true Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode|Expr\NewNode|Decl\AttributeNode $node
     */
    private static function hasCallArguments(Node $node): bool
    {
        return $node instanceof Expr\FunctionCallNode
            || $node instanceof Expr\MethodCallNode
            || $node instanceof Expr\StaticCallNode
            || $node instanceof Expr\NewNode
            || $node instanceof Decl\AttributeNode;
    }

    private static function checkEnum(Decl\EnumNode $enum, string $name, DiagnosticBag $bag): void
    {
        $scalar = $enum->scalarType();
        if ($scalar instanceof Decl\TypeNode && !self::isValidEnumBacking($scalar)) {
            self::error(
                bag: $bag,
                node: $scalar,
                code: DiagnosticCode::INVALID_ENUM_MEMBER,
                message: 'Enum backing type must be int or string, ' . ZendTypeString::of($scalar) . ' given',
            );
        }

        $seenConsts = [];
        foreach ($enum->members() as $member) {
            $message = self::enumViolation(enum: $enum, member: $member, name: $name, seenConsts: $seenConsts);
            if ($message !== null) {
                self::error(bag: $bag, node: $member, code: DiagnosticCode::INVALID_ENUM_MEMBER, message: $message);
            }
        }
    }

    private static function isValidEnumBacking(Decl\TypeNode $scalar): bool
    {
        if ($scalar->isNullable() || $scalar->isUnion() || $scalar->isIntersection()) {
            return false;
        }
        $name = strtolower($scalar->name());

        return $name === 'int' || $name === 'string';
    }

    /**
     * @param string              $name       the enum as Zend's messages print it
     * @param array<string, true> $seenConsts
     */
    private static function enumViolation(Decl\EnumNode $enum, Node $member, string $name, array &$seenConsts): ?string
    {
        if ($member instanceof Decl\PropertyNode) {
            return "Enum {$name} cannot include properties";
        }
        if ($member instanceof Decl\ClassConstantNode) {
            return self::recordUnique(seen: $seenConsts, key: $member->name())
                ? null
                : "Cannot redefine class constant {$name}::{$member->name()}";
        }
        if (!$member instanceof Decl\EnumCaseNode) {
            return null;
        }
        $case = $member->name();

        // zend_compile_enum_case(), then zend_declare_class_constant_ex().
        return match (true) {
            $enum->scalarType() === null && $member->value() !== null => "Case {$case} of non-backed enum {$name} must not have a value",
            $enum->scalarType() !== null && $member->value() === null => "Case {$case} of backed enum {$name} must have a value",
            strtolower($case) === 'class' => self::RESERVED_CONSTANT,
            !self::recordUnique(seen: $seenConsts, key: $case) => "Cannot redefine class constant {$name}::{$case}",
            default => null,
        };
    }

    /** @param string $name the class-like as Zend's messages print it */
    private static function checkClassLike(Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode $owner, string $name, DiagnosticBag $bag): void
    {
        $seen = ['const' => [], 'prop' => []];
        foreach ($owner->members() as $member) {
            self::checkClassMemberDuplicates(member: $member, ownerName: $name, seen: $seen, bag: $bag);
        }
    }

    /** @param array{const: array<string, true>, prop: array<string, true>} $seen */
    private static function checkClassMemberDuplicates(
        Node $member,
        string $ownerName,
        array &$seen,
        DiagnosticBag $bag,
    ): void {
        // A constant named `class` is refused as Zend declares it, before any duplicate (checkValue()).
        if ($member instanceof Decl\ClassConstantNode && strtolower($member->name()) !== 'class' && !self::recordUnique(seen: $seen['const'], key: $member->name())) {
            self::error(
                bag: $bag,
                node: $member,
                code: DiagnosticCode::INVALID_MEMBER_MODIFIER,
                message: "Cannot redefine class constant {$ownerName}::{$member->name()}",
            );
        } elseif ($member instanceof Decl\PropertyNode && !self::recordUnique(seen: $seen['prop'], key: $member->name())) {
            self::error(
                bag: $bag,
                node: $member,
                code: DiagnosticCode::INVALID_MEMBER_MODIFIER,
                message: "Cannot redeclare {$ownerName}::\${$member->name()}",
            );
        } elseif ($member instanceof Decl\MethodNode && strtolower($member->name()) === '__construct') {
            self::checkPromotedDuplicates(method: $member, ownerName: $ownerName, seenProps: $seen['prop'], bag: $bag);
        }
    }

    /** @param array<string, true> $seenProps */
    private static function checkPromotedDuplicates(Decl\MethodNode $method, string $ownerName, array &$seenProps, DiagnosticBag $bag): void
    {
        foreach ($method->params() as $param) {
            if ($param->isPromoted() && !self::recordUnique(seen: $seenProps, key: $param->name())) {
                self::error(
                    bag: $bag,
                    node: $param,
                    code: DiagnosticCode::INVALID_MEMBER_MODIFIER,
                    message: "Cannot redeclare {$ownerName}::\${$param->name()}",
                );
            }
        }
    }

    private static function checkCallable(
        Decl\MethodNode|Decl\FunctionNode|Expr\ClosureNode|Expr\ArrowFunctionNode $owner,
        LocalDeclarationScope $scope,
        DiagnosticBag $bag,
    ): void {
        $params = $owner->params();
        $last = \count($params) - 1;
        $seen = [];

        foreach ($params as $index => $param) {
            if (!self::recordUnique(seen: $seen, key: $param->name())) {
                self::error(
                    bag: $bag,
                    node: $param,
                    code: DiagnosticCode::INVALID_PARAMETER_NAME,
                    message: "Redefinition of parameter \${$param->name()}",
                );
            }
            if ($param->isVariadic() && $index < $last) {
                self::error(
                    bag: $bag,
                    node: $param,
                    code: DiagnosticCode::INVALID_PARAMETER_NAME,
                    message: 'Only the last parameter can be variadic',
                );
            }
            self::checkSingleParam(param: $param, owner: $owner, scope: $scope, bag: $bag);
        }
    }

    private static function checkSingleParam(Decl\ParamNode $param, Node $owner, LocalDeclarationScope $scope, DiagnosticBag $bag): void
    {
        $name = $param->name();
        $reserved = match (true) {
            $name === 'this' => 'Cannot use $this as parameter',
            isset(self::AUTO_GLOBALS[$name]) => "Cannot re-assign auto-global variable {$name}",
            default => null,
        };
        if ($reserved !== null) {
            self::error(bag: $bag, node: $param, code: DiagnosticCode::INVALID_PARAMETER_NAME, message: $reserved);
        }
        if ($param->isVariadic() && $param->default_() !== null) {
            self::error(
                bag: $bag,
                node: $param,
                code: DiagnosticCode::INVALID_PARAMETER_NAME,
                message: 'Variadic parameter cannot have a default value',
            );
        }
        if ($param->isPromoted()) {
            self::checkPromotedParam(param: $param, owner: $owner, scope: $scope, bag: $bag);
        }
    }

    private static function checkPromotedParam(Decl\ParamNode $param, Node $owner, LocalDeclarationScope $scope, DiagnosticBag $bag): void
    {
        $inInterface = ($scope->flags & self::IN_INTERFACE) !== 0;
        $inReadonlyClass = ($scope->flags & self::IN_READONLY_CLASS) !== 0;
        if (!$param->isFinal()) {
            $violation = self::promotionViolation(param: $param, owner: $owner, inInterface: $inInterface);
            if ($violation !== null) {
                self::error(bag: $bag, node: $param, code: DiagnosticCode::INVALID_PARAMETER_NAME, message: $violation);

                return;
            }
        }
        if (($param->isReadonly() || $inReadonlyClass) && $param->type() === null) {
            self::error(
                bag: $bag,
                node: $param,
                code: DiagnosticCode::INVALID_MEMBER_MODIFIER,
                message: "Readonly property {$scope->class}::\${$param->name()} must have type",
            );
        }
    }

    private static function promotionViolation(Decl\ParamNode $param, Node $owner, bool $inInterface): ?string
    {
        if (!$owner instanceof Decl\MethodNode || strtolower($owner->name()) !== '__construct') {
            return 'Cannot declare promoted property outside a constructor';
        }

        return match (true) {
            $inInterface, $owner->isAbstract(), $owner->body() === null => 'Cannot declare promoted property in an abstract constructor',
            $param->isVariadic() => 'Cannot declare variadic promoted property',
            default => null,
        };
    }

    /** zend_compile_prop_decl() before the type: the property's modifiers and where it is declared. */
    private static function checkProperty(Decl\PropertyNode $property, LocalDeclarationScope $scope, DiagnosticBag $bag): void
    {
        $message = self::structurePropertyViolation(property: $property, inInterface: ($scope->flags & self::IN_INTERFACE) !== 0, version: $scope->version);
        if ($message !== null) {
            self::error(bag: $bag, node: $property, code: DiagnosticCode::INVALID_MEMBER_MODIFIER, message: $message);
        }
    }

    /**
     * zend_compile_prop_decl() before the types: final with private, a
     * static property's set visibility (PHP 8.4), an interface's modifiers,
     * then the hooks an interface or an abstract property needs.
     */
    private static function structurePropertyViolation(Decl\PropertyNode $property, bool $inInterface, PhpVersion $version): ?string
    {
        return match (true) {
            $property->isFinal() && $property->visibility() === Visibility::Private => 'Property cannot be both final and private',
            $property->isStatic() && $property->writeVisibility() !== null && $version === PhpVersion::Php84 => 'Static property may not have asymmetric visibility',
            $inInterface => self::interfacePropertyViolation($property),
            $property->isAbstract() && $property->hooks() === [] => 'Only hooked properties may be declared abstract',
            default => null,
        };
    }

    private static function interfacePropertyViolation(Decl\PropertyNode $property): ?string
    {
        return match (true) {
            $property->isFinal() => 'Property in interface cannot be final',
            $property->visibility() !== Visibility::Public => 'Property in interface cannot be protected or private',
            $property->isAbstract() => 'Property in interface cannot be explicitly abstract. All interface members are implicitly abstract',
            $property->hooks() === [] => 'Interfaces may only include hooked properties',
            default => null,
        };
    }

    /**
     * zend_compile_prop_decl() for a readonly property, by itself or by its
     * class: a type, no default value before PHP 8.6, not static.
     *
     * @param string $where the property as Zend's messages print it, `C::$p`
     */
    private static function readonlyPropertyViolation(Decl\PropertyNode $property, bool $inReadonlyClass, PhpVersion $version, string $where): ?string
    {
        if (!$property->isReadonly() && !$inReadonlyClass) {
            return null;
        }

        return match (true) {
            $property->type() === null => "Readonly property {$where} must have type",
            $property->default_() !== null && $version !== PhpVersion::Php86 => "Readonly property {$where} cannot have default value",
            $property->isStatic() => "Static property {$where} cannot be readonly",
            default => null,
        };
    }

    /** zend_compile_class_const_decl() after the type, before the value: a private constant may not be final. */
    private static function checkClassConstant(Decl\ClassConstantNode $constant, LocalDeclarationScope $scope, DiagnosticBag $bag): void
    {
        if (self::isPrivateFinal($constant)) {
            self::error(bag: $bag, node: $constant, code: DiagnosticCode::INVALID_MEMBER_MODIFIER, message: "Private constant {$scope->class}::{$constant->name()} cannot be final as it is not visible to other classes");
        }
    }

    private static function isPrivateFinal(Decl\ClassConstantNode $constant): bool
    {
        return $constant->isFinal() && $constant->visibility() === Visibility::Private;
    }

    /**
     * zend_declare_typed_class_constant(), after the value: an interface's
     * constant is public. Not for a private final one: checkClassConstant()
     * reported it.
     */
    private static function interfaceConstantViolation(Decl\ClassConstantNode $constant, LocalDeclarationScope $scope): ?string
    {
        return ($scope->flags & self::IN_INTERFACE) !== 0 && $constant->visibility() !== Visibility::Public && !self::isPrivateFinal($constant)
            ? "Access type for interface constant {$scope->class}::{$constant->name()} must be public"
            : null;
    }

    /**
     * zend_compile_args() and zend_compile_attributes(): the first argument
     * out of place, or an attribute's unpacking or named argument given
     * twice. A positional argument after an unpacking is that error first.
     *
     * @param list<Node> $arguments
     */
    private static function checkArguments(array $arguments, DiagnosticBag $bag, bool $attribute): void
    {
        $names = [];
        $unpacked = false;
        foreach ($arguments as $argument) {
            $message = self::argumentError(argument: $argument, names: $names, unpacked: $unpacked, attribute: $attribute);

            if ($message !== null) {
                self::error(bag: $bag, node: $argument, code: DiagnosticCode::INVALID_ARGUMENT_ORDER, message: $message);

                return;
            }
            if ($argument instanceof Expr\NamedArgumentNode) {
                $names[$argument->name()] = true;
            }
            $unpacked = $unpacked || $argument instanceof Expr\SpreadNode;
        }
    }

    /** @param array<string, bool> $names the names given before $argument */
    private static function argumentError(Node $argument, array $names, bool $unpacked, bool $attribute): ?string
    {
        $spread = $argument instanceof Expr\SpreadNode;

        return match (true) {
            $attribute && $spread => 'Cannot use unpacking in attribute argument list',
            $argument instanceof Expr\NamedArgumentNode => $attribute && ($names[$argument->name()] ?? false) ? "Duplicate named parameter \${$argument->name()}" : null,
            !$spread && $unpacked => 'Cannot use positional argument after argument unpacking',
            $names !== [] => $spread ? 'Cannot use argument unpacking after named arguments' : 'Cannot use positional argument after named argument',
            default => null,
        };
    }

    /** @param array<string, true> $seen */
    private static function recordUnique(array &$seen, string $key): bool
    {
        if (isset($seen[$key])) {
            return false;
        }
        $seen[$key] = true;

        return true;
    }

    private static function error(DiagnosticBag $bag, Node $node, int $code, string $message): void
    {
        $bag->error(code: $code, pass: PassKind::TypeCheck, message: $message, span: $node->span());
    }
}
