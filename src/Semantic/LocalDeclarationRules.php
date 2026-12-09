<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\ReturnNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;

/**
 * Local compile-time constraints proven without resolving external symbols.
 *
 * Preconditions: called during the existing compiled-child type-check walk.
 * Thread-safety: stateless.
 * Side effects: adds diagnostics; never changes the AST or invokes user code.
 * Example: a unit enum case cannot have a backing value.
 * References: SPEC-001; Zend compile-time diagnostics, PHP 8.4–8.6.
 * @internal
 */
final class LocalDeclarationRules
{
    private const array AUTO_GLOBALS = [
        'GLOBALS' => true, '_SERVER' => true, '_GET' => true, '_POST' => true,
        '_FILES' => true, '_COOKIE' => true, '_SESSION' => true, '_REQUEST' => true, '_ENV' => true,
    ];

    private const array BUILTIN = [
        'int' => true, 'float' => true, 'string' => true, 'bool' => true,
        'array' => true, 'iterable' => true, 'object' => true, 'mixed' => true,
        'null' => true, 'true' => true, 'false' => true, 'callable' => true,
        'void' => true, 'never' => true,
    ];

    public static function checkOwner(Node $node, bool $inNever, DiagnosticBag $bag): void
    {
        if ($node instanceof Decl\EnumNode) {
            self::checkEnum($node, $bag);
        } elseif ($node instanceof Decl\ParamNode) {
            self::checkParameter($node, $bag);
        } elseif ($node instanceof Expr\FunctionCallNode || $node instanceof Expr\MethodCallNode || $node instanceof Expr\StaticCallNode || $node instanceof Expr\NewNode) {
            self::checkArguments($node->arguments(), $bag);
        } elseif ($inNever && $node instanceof ReturnNode) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_NEVER_RETURN, message: 'A never-returning function must not return');
        }

        $type = self::declaredType($node);
        if ($type instanceof Decl\TypeNode) {
            self::checkType($type, $bag);
        }
    }

    public static function neverScope(Node $node, bool $inherited): bool
    {
        if ($node instanceof Decl\FunctionNode || $node instanceof Decl\MethodNode || $node instanceof Expr\ClosureNode) {
            $type = $node->returnType();

            return $type instanceof Decl\TypeNode && strtolower($type->name()) === 'never';
        }

        return !$node instanceof Expr\ArrowFunctionNode && !$node instanceof Decl\PropertyHookNode && $inherited;
    }

    private static function declaredType(Node $node): ?Node
    {
        return match (true) {
            $node instanceof Decl\ParamNode, $node instanceof Decl\PropertyNode, $node instanceof Decl\ClassConstantNode => $node->type(),
            $node instanceof Decl\FunctionNode, $node instanceof Decl\MethodNode, $node instanceof Expr\ClosureNode, $node instanceof Expr\ArrowFunctionNode => $node->returnType(),
            default => null,
        };
    }

    private static function checkEnum(Decl\EnumNode $enum, DiagnosticBag $bag): void
    {
        foreach ($enum->members() as $member) {
            $message = self::enumViolation($enum, $member);
            if ($message !== null) {
                self::error(bag: $bag, node: $member, code: DiagnosticCode::INVALID_ENUM_MEMBER, message: $message);
            }
        }
    }

    private static function enumViolation(Decl\EnumNode $enum, Node $member): ?string
    {
        $name = $enum->name();
        if ($member instanceof Decl\PropertyNode) {
            return "Enum {$name} cannot include properties";
        }
        if (!$member instanceof Decl\EnumCaseNode) {
            return null;
        }

        $case = $member->name();

        return match (true) {
            $enum->scalarType() === null && $member->value() !== null => "Case {$case} of non-backed enum {$name} must not have a value",
            $enum->scalarType() !== null && $member->value() === null => "Case {$case} of backed enum {$name} must have a value",
            default => null,
        };
    }

    private static function checkParameter(Decl\ParamNode $param, DiagnosticBag $bag): void
    {
        $name = $param->name();
        $message = match (true) {
            $name === 'this' => 'Cannot use $this as parameter',
            isset(self::AUTO_GLOBALS[$name]) => "Cannot re-assign auto-global variable {$name}",
            default => null,
        };
        if ($message !== null) {
            self::error(bag: $bag, node: $param, code: DiagnosticCode::INVALID_PARAMETER_NAME, message: $message);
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

    private static function checkType(Decl\TypeNode $type, DiagnosticBag $bag): void
    {
        $message = self::typeViolation($type);
        if ($message !== null) {
            self::error(bag: $bag, node: $type, code: DiagnosticCode::INVALID_DECLARATION_TYPE, message: $message);
        }
    }

    private static function typeViolation(Decl\TypeNode $type): ?string
    {
        $name = strtolower($type->name());
        if ($type->isNullable()) {
            return match ($name) {
                'mixed' => 'Type mixed cannot be marked as nullable since mixed already includes null',
                'null' => 'null cannot be marked as nullable',
                'void', 'never' => "Type {$name} can only be used as a standalone type",
                default => null,
            };
        }
        if ($type->isUnion()) {
            return self::unionViolation($type);
        }
        if ($type->isIntersection()) {
            return self::intersectionViolation($type);
        }

        return null;
    }

    private static function unionViolation(Decl\TypeNode $type): ?string
    {
        $seen = [];
        foreach ($type->parts() as $part) {
            if (!$part instanceof Decl\TypeNode) {
                return null;
            }
            if ($part->isIntersection()) {
                $violation = self::intersectionViolation($part);
                if ($violation !== null) {
                    return $violation;
                }
                continue;
            }
            $name = strtolower($part->name());
            if (\in_array(needle: $name, haystack: ['mixed', 'void', 'never'], strict: true)) {
                return "Type {$name} can only be used as a standalone type";
            }
            if (isset($seen[$name])) {
                return "Duplicate type {$name} is redundant";
            }
            $seen[$name] = true;
        }

        return self::redundancy($seen);
    }

    /** @param array<string, true> $seen */
    private static function redundancy(array $seen): ?string
    {
        return match (true) {
            isset($seen['iterable'], $seen['array']) => 'Duplicate type array is redundant',
            isset($seen['bool'], $seen['false']) => 'Duplicate type false is redundant',
            isset($seen['bool'], $seen['true']) => 'Duplicate type true is redundant',
            isset($seen['true'], $seen['false']) => 'Type contains both true and false, bool must be used instead',
            default => null,
        };
    }

    private static function intersectionViolation(Decl\TypeNode $type): ?string
    {
        $seen = [];
        foreach ($type->parts() as $part) {
            if (!$part instanceof Decl\TypeNode) {
                return null;
            }
            $name = strtolower($part->name());
            if (isset(self::BUILTIN[$name])) {
                return "Type {$name} cannot be part of an intersection type";
            }
            if (isset($seen[$name])) {
                return "Duplicate type {$name} is redundant";
            }
            $seen[$name] = true;
        }

        return null;
    }

    private static function error(DiagnosticBag $bag, Node $node, int $code, string $message): void
    {
        $bag->error(code: $code, pass: PassKind::TypeCheck, message: $message, span: $node->span());
    }
}
