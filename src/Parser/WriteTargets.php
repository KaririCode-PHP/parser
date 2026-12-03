<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser;

use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\TokenKind;

/**
 * What PHP's compiler accepts as the target of a write: not a call, a
 * nullsafe chain or `$GLOBALS` itself, `$this` only where the write does
 * not rebind it, and under the dimensions and properties of the target a
 * variable, a static property or a call, never a temporary value. PHP 8.6
 * writes a property of an object a constant holds, and writes through the
 * result of an assignment.
 *
 * Preconditions: $target is a variable (isVariable()), or any expression
 * for WriteKind::ListElement.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: WriteTargets::verdict(target: $left, kind: WriteKind::Assign).
 * References: zend_ensure_writable_variable(), zend_can_write_to_variable()
 * and zend_compile_var_inner() in php-src's zend_compile.c; RFC
 * const_object_property_write (PHP 8.6); ADR-016.
 *
 * @internal
 */
final class WriteTargets
{
    private const string TEMPORARY = 'Cannot use temporary expression in write context';

    private const string WRITABLE = 'Assignments can only happen to writable values';

    private const string BUILT_IN = 'Cannot use result of built-in function in write context';

    /** Literals PHP compiles as constants: under a property, PHP 8.6 writes through them too. */
    private const array CONSTANT_LITERALS = ['KwTrue' => true, 'KwFalse' => true, 'KwNull' => true];

    /** Zend's `variable`: a variable, a dimension, a property, a static property or a call, outside parentheses. */
    public static function isVariable(Node $node): bool
    {
        return $node->attribute('parenthesized') !== true && match (true) {
            $node instanceof Expr\VariableNode, $node instanceof Expr\ArrayAccessNode, $node instanceof Expr\PropertyAccessNode,
            $node instanceof Expr\FunctionCallNode, $node instanceof Expr\MethodCallNode, $node instanceof Expr\StaticCallNode => true,
            $node instanceof Expr\ClassConstAccessNode => \str_starts_with($node->member(), '$'),
            default => false,
        };
    }

    /**
     * Why PHP rejects writing $target as $kind writes it, then the feature
     * PHP 8.6 accepts the write as (null: no version accepts it); null when
     * every version accepts the write.
     *
     * @return array{string, ?string}|null
     */
    public static function verdict(Node $target, WriteKind $kind): ?array
    {
        $direct = $kind === WriteKind::Reference ? self::reference($target) : self::direct($target, $kind);

        return $direct === null ? self::through($target, $kind) : [$direct, null];
    }

    /** The source of `= &`: a call is fine; nullsafe chains and $GLOBALS have messages of their own. */
    private static function reference(Node $target): ?string
    {
        return match (true) {
            self::isNullsafe($target)          => 'Cannot take reference of a nullsafe chain',
            self::isNamed($target, '$GLOBALS') => 'Cannot acquire reference to $GLOBALS',
            default                            => null,
        };
    }

    private static function direct(Node $target, WriteKind $kind): ?string
    {
        $list = $kind === WriteKind::ListElement;

        return match (true) {
            $target instanceof Expr\FunctionCallNode => "Can't use function return value in write context",
            $target instanceof Expr\MethodCallNode,
            $target instanceof Expr\StaticCallNode   => $list && self::isNullsafe($target) ? self::WRITABLE : "Can't use method return value in write context",
            self::isNullsafe($target)                => $list ? self::WRITABLE : "Can't use nullsafe operator in write context",
            self::isNamed($target, '$GLOBALS')       => '$GLOBALS can only be modified using the $GLOBALS[$name] = $value syntax',
            self::isNamed($target, '$this')          => self::this($kind),
            $target instanceof Expr\ArrayAccessNode  => $target->index() === null ? self::append($kind) : null,
            default                                  => null,
        };
    }

    /** `$this` may be read-modified and referenced, never rebound or unset. */
    private static function this(WriteKind $kind): ?string
    {
        return match ($kind) {
            WriteKind::Assign, WriteKind::Coalesce, WriteKind::ListElement => 'Cannot re-assign $this',
            WriteKind::Unset => 'Cannot unset $this',
            default          => null,
        };
    }

    /** An append (`$a[]`) writes only. */
    private static function append(WriteKind $kind): ?string
    {
        return match ($kind) {
            WriteKind::Coalesce, WriteKind::Element => 'Cannot use [] for reading',
            WriteKind::Unset => 'Cannot use [] for unsetting',
            default          => null,
        };
    }

    /**
     * The base under the dimensions and properties of $target: a variable,
     * a static property or a call; any other base is a temporary value.
     *
     * @return array{string, ?string}|null
     */
    private static function through(Node $target, WriteKind $kind): ?array
    {
        $base     = $target;
        $property = false;

        while ($base instanceof Expr\ArrayAccessNode || $base instanceof Expr\PropertyAccessNode) {
            $property = $property || $base instanceof Expr\PropertyAccessNode;
            $base     = $base instanceof Expr\PropertyAccessNode ? $base->object() : $base->array();
        }

        if (self::isWritableBase($base)) {
            return null;
        }

        $message = $kind === WriteKind::ListElement ? self::WRITABLE : (self::isClone($base) ? self::BUILT_IN : self::TEMPORARY);

        return [$message, self::acceptedBy86(base: $base, property: $property, kind: $kind)];
    }

    /** A constant under a property, or the result of an assignment outside a destructuring list. */
    private static function acceptedBy86(Node $base, bool $property, WriteKind $kind): ?string
    {
        return match (true) {
            $property && self::isConstant($base, $kind) => 'Writing a property of an object held in a constant',
            $kind !== WriteKind::ListElement && $base instanceof Expr\AssignNode && $base->operator() === TokenKind::Assign => 'Writing through the result of an assignment',
            default => null,
        };
    }

    private static function isWritableBase(Node $base): bool
    {
        return match (true) {
            $base instanceof Expr\VariableNode, $base instanceof Expr\MethodCallNode, $base instanceof Expr\StaticCallNode => true,
            $base instanceof Expr\FunctionCallNode     => !self::isClone($base),
            $base instanceof Expr\ClassConstAccessNode => \str_starts_with($base->member(), '$'),
            default                                    => false,
        };
    }

    /**
     * A global or class constant; true, false and null except as a `&`
     * element, where PHP 8.6 still substitutes them at compile time.
     */
    private static function isConstant(Node $node, WriteKind $kind): bool
    {
        return match (true) {
            $node instanceof Expr\NameNode             => true,
            $node instanceof Expr\LiteralNode          => $kind !== WriteKind::Element && isset(self::CONSTANT_LITERALS[$node->literalKind()->name]),
            $node instanceof Expr\ClassConstAccessNode => \strtolower($node->member()) !== 'class',
            default                                    => false,
        };
    }

    /** `clone $x` or `clone(...)`, a built-in function since PHP 8.5. */
    private static function isClone(Node $node): bool
    {
        return ($node instanceof Expr\UnaryNode && $node->operator() === TokenKind::KwClone)
            || ($node instanceof Expr\FunctionCallNode && $node->callee()->attribute('intrinsicGlobal') === true);
    }

    /** Whether a nullsafe operator in the chain of $node short-circuits it (zend_ast_is_short_circuited()). */
    private static function isNullsafe(Node $node): bool
    {
        for ($link = $node; $link !== null; $link = self::container($link)) {
            if (($link instanceof Expr\PropertyAccessNode || $link instanceof Expr\MethodCallNode) && $link->isNullSafe()) {
                return true;
            }
        }

        return false;
    }

    /** What a fetch or call of a chain fetches from; null at the base of the chain. */
    private static function container(Node $node): ?Node
    {
        return match (true) {
            $node instanceof Expr\PropertyAccessNode, $node instanceof Expr\MethodCallNode => $node->object(),
            $node instanceof Expr\ArrayAccessNode      => $node->array(),
            $node instanceof Expr\StaticCallNode       => $node->class_(),
            $node instanceof Expr\ClassConstAccessNode => \str_starts_with($node->member(), '$') ? $node->class_() : null,
            default                                    => null,
        };
    }

    private static function isNamed(Node $node, string $name): bool
    {
        return $node instanceof Expr\VariableNode && $node->name() === $name;
    }
}
