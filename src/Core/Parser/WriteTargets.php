<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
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
 * for WriteKind::ListElement; a VariableNode goes to special() when its
 * name is one of SPECIAL_VARIABLES, and to no check otherwise.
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

    /** The variables a write may refuse: `$GLOBALS` and `$this` (special()); any other takes every write. */
    public const array SPECIAL_VARIABLES = ['$GLOBALS' => true, '$this' => true];

    /** How a temporary value lies under a write: written itself, or below a property or a dimension. */
    private const int NONE      = 0;
    private const int PROPERTY  = 1;
    private const int DIMENSION = 2;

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

    /** An append to `$GLOBALS` itself (is_globals_fetch()). */
    public static function isGlobalsAppend(Node $node): bool
    {
        if (!$node instanceof Expr\ArrayAccessNode || $node->index() !== null) {
            return false;
        }

        $array = $node->array();

        return $array instanceof Expr\VariableNode && $array->name() === '$GLOBALS';
    }

    /** Whether the chain of dimensions and properties of $node holds an append to `$GLOBALS`. */
    public static function hasGlobalsAppend(Node $node): bool
    {
        while ($node instanceof Expr\ArrayAccessNode || $node instanceof Expr\PropertyAccessNode) {
            if (self::isGlobalsAppend($node)) {
                return true;
            }
            $node = $node instanceof Expr\PropertyAccessNode ? $node->object() : $node->array();
        }

        return false;
    }

    /**
     * Why PHP rejects writing $target, no VariableNode (special()), as
     * $kind writes it, then the feature PHP 8.6 accepts the write as (null:
     * no version accepts it); null when every version accepts the write.
     * An append to `$GLOBALS` in its chain is an error first
     * (zend_delayed_compile_dim()), but that unset() takes itself, which
     * Zend unsets as a global (zend_compile_unset()).
     *
     * @return array{string, ?string}|null
     */
    public static function verdict(Node $target, WriteKind $kind): ?array
    {
        if (($kind !== WriteKind::Unset || !self::isGlobalsAppend($target)) && self::hasGlobalsAppend($target)) {
            return ['Cannot append to $GLOBALS', null];
        }

        if (!$target instanceof Expr\PropertyAccessNode && !$target instanceof Expr\ArrayAccessNode) {
            return self::other($target, $kind);
        }

        // A dimension or a property: a nullsafe link short-circuits it, an
        // append only writes, and under its links a variable, a static
        // property or a call is writable; any other base is a temporary value.
        $base     = $target;
        $property = false;

        do {
            if ($base instanceof Expr\ArrayAccessNode) {
                $base = $base->array();
            } else {
                if ($base->isNullSafe()) {
                    return [self::nullsafe($kind), null];
                }

                $property = true;
                $base     = $base->object();
            }
        } while ($base instanceof Expr\PropertyAccessNode || $base instanceof Expr\ArrayAccessNode);

        return self::chainedVerdict(base: $base, target: $target, kind: $kind, property: $property);
    }

    /** @return array{string, ?string}|null */
    private static function chainedVerdict(Node $base, Node $target, WriteKind $kind, bool $property): ?array
    {
        $append = $target instanceof Expr\ArrayAccessNode && $target->index() === null ? self::append($kind) : null;

        // A variable has no chain a nullsafe operator could short-circuit.
        return match (true) {
            $base instanceof Expr\VariableNode => $append === null ? null : [$append, null],
            self::isShortCircuited($base)            => [self::nullsafe($kind), null],
            $append !== null                   => [$append, null],
            self::isWritableBase($base)        => null,
            default                            => self::temporary($base, $property ? self::PROPERTY : self::DIMENSION, $kind),
        };
    }

    /**
     * Why PHP rejects writing the variable $name, one of SPECIAL_VARIABLES,
     * as $kind writes: `$GLOBALS` itself is no writable variable; `$this`
     * may be read-modified and referenced, never rebound or unset.
     */
    public static function special(string $name, WriteKind $kind): ?string
    {
        return $name === '$GLOBALS'
            ? ($kind === WriteKind::Reference ? 'Cannot acquire reference to $GLOBALS' : '$GLOBALS can only be modified using the $GLOBALS[$name] = $value syntax')
            : self::this($kind);
    }

    /**
     * A call, which a reference may take and no write may target; a
     * static property; in a destructuring list, any other expression.
     *
     * @return array{string, ?string}|null
     */
    private static function other(Node $target, WriteKind $kind): ?array
    {
        $nullsafe = self::isShortCircuited($target);
        $message  = match (true) {
            $target instanceof Expr\FunctionCallNode => $kind === WriteKind::Reference ? null : "Can't use function return value in write context",
            $target instanceof Expr\MethodCallNode,
            $target instanceof Expr\StaticCallNode   => self::methodCall($kind, $nullsafe),
            $nullsafe                                => self::nullsafe($kind),
            default                                  => null,
        };

        if ($message !== null) {
            return [$message, null];
        }

        return self::isWritableBase($target) ? null : self::temporary($target, self::NONE, $kind);
    }

    private static function methodCall(WriteKind $kind, bool $nullsafe): ?string
    {
        return match (true) {
            $kind === WriteKind::Reference                => $nullsafe ? 'Cannot take reference of a nullsafe chain' : null,
            $kind === WriteKind::ListElement && $nullsafe => self::WRITABLE,
            default                                       => "Can't use method return value in write context",
        };
    }

    private static function nullsafe(WriteKind $kind): string
    {
        return match ($kind) {
            WriteKind::Reference   => 'Cannot take reference of a nullsafe chain',
            WriteKind::ListElement => self::WRITABLE,
            default                => "Can't use nullsafe operator in write context",
        };
    }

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
     * A temporary value under a write, below a property or a dimension
     * link or written itself (NONE): the message, then what PHP 8.6
     * accepts of it.
     *
     * @return array{string, ?string}
     */
    private static function temporary(Node $base, int $link, WriteKind $kind): array
    {
        $message = $kind === WriteKind::ListElement ? self::WRITABLE : (self::isClone($base) ? self::BUILT_IN : self::TEMPORARY);

        return [$message, self::acceptedBy86($base, $link, $kind)];
    }

    /**
     * A constant under a property, the result of an assignment outside a
     * destructuring list, or the result of a pipe under a link, which PHP
     * 8.6 compiles as the call it is (GH-22490).
     */
    private static function acceptedBy86(Node $base, int $link, WriteKind $kind): ?string
    {
        return match (true) {
            $link === self::PROPERTY && self::isConstant($base, $kind) => 'Writing a property of an object held in a constant',
            $kind !== WriteKind::ListElement && $base instanceof Expr\AssignNode && $base->operator() === TokenKind::Assign => 'Writing through the result of an assignment',
            $link !== self::NONE && $base instanceof Expr\BinaryNode && $base->operator() === TokenKind::PipeForward => 'Writing through the result of a pipe',
            default => null,
        };
    }

    /** A call or a static property, a writable base other than a variable (verdict() and fetch() take those first). */
    private static function isWritableBase(Node $base): bool
    {
        return match (true) {
            $base instanceof Expr\MethodCallNode, $base instanceof Expr\StaticCallNode => true,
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

    /**
     * Whether a function that returns by reference returns or yields $value
     * through a nullsafe chain, which PHP rejects (zend_compile_return(),
     * zend_compile_yield(), zend_assert_not_short_circuited()): null when it
     * does not; false for a fetch, which every version takes for writing;
     * true for a method or static call, which only PHP 8.6 does. Only a
     * fetch or a call is a link of a chain (container()).
     */
    public static function nullsafeReference(Node $value): ?bool
    {
        return self::isShortCircuited($value) ? $value instanceof Expr\MethodCallNode || $value instanceof Expr\StaticCallNode : null;
    }

    /** `clone $x` or `clone(...)`, a built-in function since PHP 8.5. */
    private static function isClone(Node $node): bool
    {
        return ($node instanceof Expr\UnaryNode && $node->operator() === TokenKind::KwClone)
            || ($node instanceof Expr\FunctionCallNode && $node->callee()->attribute('intrinsicGlobal') === true);
    }

    /** Whether a nullsafe operator in the chain of $node short-circuits it (zend_ast_is_short_circuited()). */
    public static function isShortCircuited(Node $node): bool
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
}
