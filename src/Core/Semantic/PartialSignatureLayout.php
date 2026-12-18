<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\ResourceBudget;

/**
 * Maps captured arguments and placeholders onto a known function signature.
 * Preconditions: parsed PFA and ordered declaration parameters.
 * Thread-safety: stateless.
 * Side effects: cooperative resource checkpoints.
 * Example: violation($function->params(), $partial->arguments(), null).
 * References: Zend 8.6 runtime signature contracts.
 *
 * @internal
 */
final class PartialSignatureLayout
{
    /**
     * @param list<ParamNode> $params
     * @param list<Node> $arguments
     */
    public static function violation(array $params, array $arguments, ?ResourceBudget $budget): ?string
    {
        [$names, $required, $variadic] = self::signature($params, $budget);
        $used = [];
        $position = 0;
        foreach ($arguments as $argument) {
            $budget?->checkpoint($argument->span());
            if ($argument instanceof Expr\VariadicPlaceholderNode || $argument instanceof Expr\SpreadNode) {
                // The rest placeholder covers remaining parameters; invalid spread
                // layouts already have a syntax diagnostic.
                return null;
            }
            $slot = $argument instanceof Expr\NamedArgumentNode ? ($names[$argument->name()] ?? null) : $position++;
            $param = self::parameterAt(params: $params, slot: $slot, variadic: $variadic);
            $message = self::argumentViolation(argument: $argument, param: $param, slot: $slot, used: $used);
            if ($message !== null) {
                return $message;
            }
            if ($slot !== null && $param !== null && !$param->isVariadic()) {
                $used[$slot] = true;
            }
        }

        return self::missingRequired($required, $used);
    }

    /** @param list<ParamNode> $params
     * @return array{array<string, int>, int, bool}
     */
    private static function signature(array $params, ?ResourceBudget $budget): array
    {
        $names = [];
        $required = 0;
        $variadic = false;
        foreach ($params as $slot => $param) {
            $budget?->checkpoint($param->span());
            $names[$param->name()] = $slot;
            if ($param->isVariadic()) {
                $variadic = true;
            } elseif ($param->default_() === null) {
                // A default preceding a required parameter is not optional.
                $required = $slot + 1;
            }
        }

        return [$names, $required, $variadic];
    }

    /** @param list<ParamNode> $params */
    private static function parameterAt(array $params, ?int $slot, bool $variadic): ?ParamNode
    {
        if ($slot !== null && isset($params[$slot])) {
            return $params[$slot];
        }

        $last = array_key_last($params);

        return $variadic && $last !== null ? $params[$last] : null;
    }

    /** @param array<int, true> $used */
    private static function argumentViolation(Node $argument, ?ParamNode $param, ?int $slot, array $used): ?string
    {
        if ($param === null) {
            return $slot === null ? 'unknown named parameter' : 'too many arguments or placeholders';
        }
        if (self::invalidNamedPlaceholder(argument: $argument, param: $param, slot: $slot)) {
            return 'named placeholder requires a known non-variadic parameter';
        }
        if (!$param->isVariadic() && $slot !== null && isset($used[$slot])) {
            return 'parameter already supplied';
        }
        if ($param->isByRef() && self::nonReferenceCapture($argument)) {
            return 'captured expression cannot be passed by reference';
        }

        return null;
    }

    private static function invalidNamedPlaceholder(Node $argument, ParamNode $param, ?int $slot): bool
    {
        return $argument instanceof Expr\NamedArgumentNode
            && $argument->value() instanceof Expr\ArgumentPlaceholderNode
            && ($slot === null || $param->isVariadic());
    }

    private static function nonReferenceCapture(Node $argument): bool
    {
        $value = $argument instanceof Expr\NamedArgumentNode ? $argument->value() : $argument;

        // Calls, offsets and member accesses may return references. Do not
        // infer their reference semantics here. Placeholders are not captures.
        return $value instanceof Expr\LiteralNode || $value instanceof Expr\BinaryNode;
    }

    /** @param array<int, true> $used */
    private static function missingRequired(int $required, array $used): ?string
    {
        for ($slot = 0; $slot < $required; ++$slot) {
            if (!isset($used[$slot])) {
                return 'missing required parameter';
            }
        }

        return null;
    }
}
