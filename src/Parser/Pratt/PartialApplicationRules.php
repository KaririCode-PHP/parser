<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser\Pratt;

use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Token\TokenCursor;

/**
 * Separates partial closure creation from immediate calls and validates its argument layout.
 *
 * Preconditions: parsed ordinary function, method or static call argument list.
 * Thread-safety: stateless.
 * Side effects: reports invalid partial applications in the cursor bag.
 * Example: PartialApplicationRules::convert($call, $cursor).
 * References: PHP 8.6 partial function application manual.
 *
 * @internal
 */
final class PartialApplicationRules
{
    public static function convert(Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode $call, TokenCursor $cursor): Node
    {
        $arguments = $call->arguments();

        if (!self::hasPartial($arguments)) {
            return $call;
        }

        if (self::nullsafeCall($call, $cursor) || !self::validLayout($arguments)) {
            $cursor->bag()?->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Invalid partial application argument layout or nullsafe call', span: $call->span());
        }

        return self::application($call);
    }

    private static function nullsafeCall(Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode $call, TokenCursor $cursor): bool
    {
        $node = $call;
        $budget = $cursor->budget;
        while (true) {
            $budget?->checkpoint($node->span());
            // A grouped callable expression is a new invocation boundary;
            // grouping a method or property receiver does not clear nullsafe.
            if ($node instanceof Expr\FunctionCallNode && $node->callee()->attribute('parenthesized') === true) {
                return false;
            }
            if (($node instanceof Expr\MethodCallNode || $node instanceof Expr\PropertyAccessNode) && $node->isNullSafe()) {
                return true;
            }

            $next = match (true) {
                $node instanceof Expr\MethodCallNode, $node instanceof Expr\PropertyAccessNode => $node->object(),
                $node instanceof Expr\FunctionCallNode => $node->callee(),
                $node instanceof Expr\StaticCallNode => $node->class_(),
                $node instanceof Expr\ArrayAccessNode => $node->array(),
                default => null,
            };
            if ($next === null) {
                return false;
            }
            $node = $next;
        }
    }

    /** @param list<Node> $arguments */
    private static function hasPartial(array $arguments): bool
    {
        if (\count($arguments) === 1 && $arguments[0] instanceof Expr\VariadicPlaceholderNode) {
            return false;
        }

        foreach ($arguments as $argument) {
            $value = $argument instanceof Expr\NamedArgumentNode ? $argument->value() : $argument;
            if ($value instanceof Expr\ArgumentPlaceholderNode || $value instanceof Expr\VariadicPlaceholderNode) {
                return true;
            }
        }

        return false;
    }

    /** @param list<Node> $arguments */
    private static function validLayout(array $arguments): bool
    {
        $names = [];
        $last = \count($arguments) - 1;
        foreach ($arguments as $index => $argument) {
            if ($argument instanceof Expr\NamedArgumentNode) {
                if (isset($names[$argument->name()])) {
                    return false;
                }
                $names[$argument->name()] = true;
            } elseif ($argument instanceof Expr\VariadicPlaceholderNode) {
                if ($index !== $last) {
                    return false;
                }
            } elseif ($names !== [] || $argument instanceof Expr\SpreadNode) {
                return false;
            }
        }

        return true;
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
