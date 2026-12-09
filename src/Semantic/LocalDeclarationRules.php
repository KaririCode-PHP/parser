<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\CatchNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\Visibility;

/**
 * Checks locally provable PHP declaration, member-modifier, parameter and argument rules.
 *
 * Preconditions: a parsed AST node with enclosing interface/readonly-class flags and target version.
 * Thread-safety: stateless.
 * Side effects: emits diagnostics to the bag without mutating the AST.
 * Example: LocalDeclarationRules::checkOwner(node: $node, flags: 0, version: PhpVersion::Php84, bag: $bag).
 * References: SPEC-001 (9821-9823, 9828); Zend/zend_compile.c (PHP 8.4-8.6).
 *
 * @internal
 */
final class LocalDeclarationRules
{
    public const int IN_INTERFACE = 1;
    public const int IN_READONLY_CLASS = 2;

    private const array AUTO_GLOBALS = [
        'GLOBALS' => true, '_SERVER' => true, '_GET' => true, '_POST' => true,
        '_FILES' => true, '_COOKIE' => true, '_SESSION' => true, '_REQUEST' => true, '_ENV' => true,
    ];

    public static function checkOwner(Node $node, int $flags, PhpVersion $version, DiagnosticBag $bag): void
    {
        if ($node instanceof Decl\EnumNode) {
            self::checkEnum(enum: $node, bag: $bag);
        } elseif ($node instanceof Decl\ClassNode || $node instanceof Decl\InterfaceNode || $node instanceof Decl\TraitNode) {
            self::checkClassLike(owner: $node, bag: $bag);
        } elseif ($node instanceof Decl\MethodNode || $node instanceof Decl\FunctionNode || $node instanceof Expr\ClosureNode || $node instanceof Expr\ArrowFunctionNode) {
            self::checkCallable(owner: $node, flags: $flags, bag: $bag);
        } else {
            self::checkLeafOwner(node: $node, flags: $flags, version: $version, bag: $bag);
        }
    }

    private static function checkLeafOwner(Node $node, int $flags, PhpVersion $version, DiagnosticBag $bag): void
    {
        if ($node instanceof Decl\PropertyHookNode && $node->param() !== null) {
            self::checkSingleParam(param: $node->param(), owner: $node, flags: $flags, bag: $bag);
        } elseif ($node instanceof Decl\PropertyNode) {
            self::checkProperty(property: $node, flags: $flags, version: $version, bag: $bag);
        } elseif ($node instanceof Decl\ClassConstantNode) {
            self::checkClassConstant(constant: $node, inInterface: ($flags & self::IN_INTERFACE) !== 0, bag: $bag);
        } elseif ($node instanceof CatchNode && $node->variable() === '$this') {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_PARAMETER_NAME, message: 'Cannot re-assign $this');
        } elseif (self::hasCallArguments($node)) {
            self::checkArguments(arguments: $node->arguments(), bag: $bag);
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

    private static function checkEnum(Decl\EnumNode $enum, DiagnosticBag $bag): void
    {
        $scalar = $enum->scalarType();
        if ($scalar instanceof Decl\TypeNode && !self::isValidEnumBacking($scalar)) {
            self::error(
                bag: $bag,
                node: $scalar,
                code: DiagnosticCode::INVALID_ENUM_MEMBER,
                message: "Enum backing type must be int or string, {$scalar->name()} given",
            );
        }

        $seenConsts = [];
        foreach ($enum->members() as $member) {
            $message = self::enumViolation(enum: $enum, member: $member, seenConsts: $seenConsts);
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

    /** @param array<string, true> $seenConsts */
    private static function enumViolation(Decl\EnumNode $enum, Node $member, array &$seenConsts): ?string
    {
        $name = $enum->name();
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
        if (!self::recordUnique(seen: $seenConsts, key: $case)) {
            return "Cannot redefine class constant {$name}::{$case}";
        }

        return match (true) {
            $enum->scalarType() === null && $member->value() !== null => "Case {$case} of non-backed enum {$name} must not have a value",
            $enum->scalarType() !== null && $member->value() === null => "Case {$case} of backed enum {$name} must have a value",
            default => null,
        };
    }

    private static function checkClassLike(Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode $owner, DiagnosticBag $bag): void
    {
        if ($owner instanceof Decl\ClassNode && $owner->isAbstract() && $owner->isFinal()) {
            self::error(
                bag: $bag,
                node: $owner,
                code: DiagnosticCode::INVALID_MEMBER_MODIFIER,
                message: 'Cannot use the final modifier on an abstract class',
            );
        }

        $seen = ['const' => [], 'prop' => []];
        foreach ($owner->members() as $member) {
            self::checkClassMemberDuplicates(member: $member, ownerName: $owner->name(), seen: $seen, bag: $bag);
        }
    }

    /** @param array{const: array<string, true>, prop: array<string, true>} $seen */
    private static function checkClassMemberDuplicates(
        Node $member,
        string $ownerName,
        array &$seen,
        DiagnosticBag $bag,
    ): void {
        if ($member instanceof Decl\ClassConstantNode && !self::recordUnique(seen: $seen['const'], key: $member->name())) {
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
        int $flags,
        DiagnosticBag $bag,
    ): void {
        if ($owner instanceof Decl\MethodNode && $owner->isAbstract() && $owner->isFinal()) {
            self::error(
                bag: $bag,
                node: $owner,
                code: DiagnosticCode::INVALID_MEMBER_MODIFIER,
                message: 'Cannot use the final modifier on an abstract method',
            );
        }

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
            self::checkSingleParam(param: $param, owner: $owner, flags: $flags, bag: $bag);
        }
    }

    private static function checkSingleParam(Decl\ParamNode $param, Node $owner, int $flags, DiagnosticBag $bag): void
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
            self::checkPromotedParam(param: $param, owner: $owner, flags: $flags, bag: $bag);
        }
    }

    private static function checkPromotedParam(Decl\ParamNode $param, Node $owner, int $flags, DiagnosticBag $bag): void
    {
        $inInterface = ($flags & self::IN_INTERFACE) !== 0;
        $inReadonlyClass = ($flags & self::IN_READONLY_CLASS) !== 0;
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
                message: "Readonly property \${$param->name()} must have type",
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

    private static function checkProperty(Decl\PropertyNode $property, int $flags, PhpVersion $version, DiagnosticBag $bag): void
    {
        $inInterface = ($flags & self::IN_INTERFACE) !== 0;
        $inReadonlyClass = ($flags & self::IN_READONLY_CLASS) !== 0;
        $message = self::structurePropertyViolation(property: $property, inInterface: $inInterface)
            ?? self::readonlyPropertyViolation(property: $property, inReadonlyClass: $inReadonlyClass, version: $version);
        if ($message !== null) {
            self::error(bag: $bag, node: $property, code: DiagnosticCode::INVALID_MEMBER_MODIFIER, message: $message);
        }
    }

    private static function structurePropertyViolation(Decl\PropertyNode $property, bool $inInterface): ?string
    {
        return match (true) {
            $inInterface && $property->hooks() === [] => 'Interfaces may only include hooked properties',
            $inInterface && $property->visibility() !== Visibility::Public => 'Property in interface cannot be protected or private',
            $property->isAbstract() && !$inInterface && $property->hooks() === [] => 'Only hooked properties may be declared abstract',
            default => null,
        };
    }

    private static function readonlyPropertyViolation(Decl\PropertyNode $property, bool $inReadonlyClass, PhpVersion $version): ?string
    {
        $name = $property->name();
        if ($property->isStatic()) {
            return match (true) {
                $property->isReadonly() || $inReadonlyClass => "Static property \${$name} cannot be readonly",
                $property->writeVisibility() !== null && $version === PhpVersion::Php84 => 'Static property may not have asymmetric visibility',
                default => null,
            };
        }
        if (!$property->isReadonly() && !$inReadonlyClass) {
            return null;
        }

        return match (true) {
            $property->type() === null => "Readonly property \${$name} must have type",
            $property->default_() !== null && $version !== PhpVersion::Php86 => "Readonly property \${$name} cannot have default value",
            default => null,
        };
    }

    private static function checkClassConstant(Decl\ClassConstantNode $constant, bool $inInterface, DiagnosticBag $bag): void
    {
        $name = $constant->name();
        $message = match (true) {
            $inInterface && $constant->visibility() !== Visibility::Public => "Access type for interface constant {$name} must be public",
            $constant->isFinal() && $constant->visibility() === Visibility::Private => "Private constant {$name} cannot be final as it is not visible to other classes",
            default => null,
        };
        if ($message !== null) {
            self::error(bag: $bag, node: $constant, code: DiagnosticCode::INVALID_MEMBER_MODIFIER, message: $message);
        }
    }

    /** @param list<Node> $arguments */
    private static function checkArguments(array $arguments, DiagnosticBag $bag): void
    {
        $named = false;
        foreach ($arguments as $argument) {
            if ($argument instanceof Expr\NamedArgumentNode) {
                $named = true;
            } elseif ($named) {
                $message = $argument instanceof Expr\SpreadNode
                    ? 'Cannot use argument unpacking after named arguments'
                    : 'Cannot use positional argument after named argument';
                self::error(bag: $bag, node: $argument, code: DiagnosticCode::INVALID_ARGUMENT_ORDER, message: $message);

                return;
            }
        }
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
