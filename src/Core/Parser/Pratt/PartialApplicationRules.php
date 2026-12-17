<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser\Pratt;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\ResourceBudget;

/**
 * Separates partial closure creation from immediate calls and checks what
 * Zend 8.6 checks compiling a call that creates a closure.
 *
 * Preconditions: parsed ordinary function, method or static call argument list.
 * Thread-safety: stateless.
 * Side effects: none; the caller reports violation() where Zend compiles the call.
 * Example: PartialApplicationRules::violation($call, $budget); PartialApplicationRules::convert($call).
 * References: PHP 8.6 partial function application manual; zend_compile_args_ex(),
 * zend_compile_call_common() and zend_compile_method_call() in php-src 8.6.0.
 *
 * @internal
 */
final class PartialApplicationRules
{
    private const int POSITIONAL = 0;
    private const int NAMED = 1;
    private const int REST = 2;
    private const int UNPACKING = 3;

    private const string REST_LAST = 'Variadic placeholder must be last';
    private const string REST_TWICE = 'Variadic placeholder may only appear once';
    private const string AFTER_NAMED = 'Cannot use positional argument after named argument';
    private const string UNPACKING_AFTER_NAMED = 'Cannot use argument unpacking after named arguments';
    private const string UNPACKING_IN_PARTIAL = 'Cannot combine partial application and unpacking';

    /**
     * zend_compile_args_ex() on a partial application: the message for an
     * argument of each kind (positional, named, the rest placeholder,
     * unpacking), by the kinds already seen (NAMED and REST bits).
     */
    private const array LAYOUT = [
        0 => [null, null, null, self::UNPACKING_IN_PARTIAL],
        self::NAMED => [self::AFTER_NAMED, null, null, self::UNPACKING_AFTER_NAMED],
        self::REST => [self::REST_LAST, self::REST_LAST, self::REST_TWICE, self::UNPACKING_IN_PARTIAL],
        self::NAMED | self::REST => [self::AFTER_NAMED, self::REST_LAST, self::REST_TWICE, self::UNPACKING_AFTER_NAMED],
    ];

    /**
     * The compile error of a call whose arguments create a closure, or null:
     * the argument layout of a partial application, then the nullsafe
     * operator of a method call. A repeated named argument is no compile
     * error: Zend throws for it when the closure is created.
     */
    public static function violation(Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode $call, ?ResourceBudget $budget): ?string
    {
        $arguments = $call->arguments();
        $partial = self::hasPartial($arguments);

        if (!$partial && !self::isFirstClassCallable($arguments)) {
            return null;
        }

        $layout = $partial ? self::layoutViolation($arguments) : null;
        if ($layout !== null || !$call instanceof Expr\MethodCallNode) {
            return $layout;
        }

        return self::shortCircuits($call, $budget) ? 'Cannot combine nullsafe operator with Closure creation' : null;
    }

    /** $call, or the partial application its placeholders make of it. */
    public static function convert(Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode $call): Node
    {
        return self::hasPartial($call->arguments()) ? self::application($call) : $call;
    }

    /**
     * The first placeholder among $arguments, a named one's included.
     *
     * @param list<Node> $arguments
     */
    public static function firstPlaceholder(array $arguments): ?Node
    {
        foreach ($arguments as $argument) {
            $value = $argument instanceof Expr\NamedArgumentNode ? $argument->value() : $argument;
            if ($value instanceof Expr\ArgumentPlaceholderNode || $value instanceof Expr\VariadicPlaceholderNode) {
                return $value;
            }
        }

        return null;
    }

    /** @param list<Node> $arguments */
    private static function hasPartial(array $arguments): bool
    {
        return !self::isFirstClassCallable($arguments) && self::firstPlaceholder($arguments) !== null;
    }

    /** @param list<Node> $arguments */
    private static function isFirstClassCallable(array $arguments): bool
    {
        return \count($arguments) === 1 && $arguments[0] instanceof Expr\VariadicPlaceholderNode;
    }

    /** @param list<Node> $arguments */
    private static function layoutViolation(array $arguments): ?string
    {
        $seen = 0;
        foreach ($arguments as $argument) {
            $kind = match (true) {
                $argument instanceof Expr\NamedArgumentNode => self::NAMED,
                $argument instanceof Expr\VariadicPlaceholderNode => self::REST,
                $argument instanceof Expr\SpreadNode => self::UNPACKING,
                default => self::POSITIONAL,
            };
            $message = self::LAYOUT[$seen][$kind];
            if ($message !== null) {
                return $message;
            }
            // Unpacking always has a message: only NAMED and REST are left to note.
            $seen |= $kind;
        }

        return null;
    }

    /**
     * Whether a nullsafe operator leaves the short-circuit chain of $call
     * open when Zend creates its closure: on the call, or on the property,
     * array, static property and call fetches its object is made of. Zend
     * emits no null check for one on `$this` (is_this_fetch()).
     */
    private static function shortCircuits(Expr\MethodCallNode $call, ?ResourceBudget $budget): bool
    {
        $node = $call;
        while ($node !== null) {
            $budget?->checkpoint($node->span());
            if (($node instanceof Expr\MethodCallNode || $node instanceof Expr\PropertyAccessNode) && $node->isNullSafe() && !self::isThis($node->object(), $budget)) {
                return true;
            }
            $node = self::chained($node);
        }

        return false;
    }

    /** The node $node's chain continues with, as zend_short_circuiting_mark_inner() marks it, or null. */
    private static function chained(Node $node): ?Node
    {
        return match (true) {
            $node instanceof Expr\MethodCallNode, $node instanceof Expr\PropertyAccessNode => $node->object(),
            $node instanceof Expr\ArrayAccessNode => $node->array(),
            $node instanceof Expr\StaticCallNode => $node->class_(),
            $node instanceof Expr\ClassConstAccessNode && \str_starts_with($node->member(), '$') => $node->class_(),
            default => null,
        };
    }

    /** is_this_fetch(): `$this`, or a variable a constant string names `this`. */
    private static function isThis(Node $node, ?ResourceBudget $budget): bool
    {
        if (!$node instanceof Expr\VariableNode) {
            return false;
        }
        $name = $node->nameExpression();

        return $name === null ? $node->name() === '$this' : self::namesThis($name, $budget);
    }

    /**
     * Whether $name is the string `this` as Zend's parser builds it:
     * string literals, joined by `.` into one (zend_ast_create_concat_op()).
     * A number never joins into `this`; any other part leaves no string.
     */
    private static function namesThis(Node $name, ?ResourceBudget $budget): bool
    {
        $string = '';
        $pending = [$name];
        while ($pending !== []) {
            $part = \array_pop($pending);
            $budget?->checkpoint($part->span());
            if ($part instanceof Expr\BinaryNode && $part->operator() === TokenKind::Concat) {
                // The left operand comes first: taken last, pushed last.
                $pending[] = $part->right();
                $pending[] = $part->left();

                continue;
            }
            if (!$part instanceof Expr\LiteralNode || !\in_array(needle: $part->literalKind(), haystack: [TokenKind::LiteralString, TokenKind::LiteralEncapsedString], strict: true)) {
                return false;
            }
            $string .= StringInterpolation::literalValue($part->value());
        }

        return $string === 'this';
    }

    private static function application(Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode $call): Expr\PartialApplicationNode
    {
        return match (true) {
            $call instanceof Expr\FunctionCallNode => new Expr\PartialApplicationNode(target: $call->callee(), arguments: $call->arguments(), nodeSpan: $call->span()),
            $call instanceof Expr\MethodCallNode => new Expr\PartialApplicationNode(target: $call->object(), arguments: $call->arguments(), nodeSpan: $call->span(), memberAccess: ['member' => $call->method(), 'nameExpression' => $call->nameExpression()]),
            default => new Expr\PartialApplicationNode(target: $call->class_(), arguments: $call->arguments(), nodeSpan: $call->span(), memberAccess: ['member' => $call->method(), 'static' => true, 'nameExpression' => $call->nameExpression()]),
        };
    }
}
