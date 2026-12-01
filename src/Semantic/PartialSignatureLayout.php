<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\ParamNode;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Parser\ResourceBudget;

/**
 * Maps captured arguments and placeholders onto a known function signature.
 * Preconditions: parsed PFA and ordered declaration parameters.
 * Thread-safety: stateless.
 * Side effects: cooperative resource checkpoints.
 * Example: violation($function->params(), $partial->arguments(), null).
 * References: Zend 8.6 runtime signature contracts.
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
            $message = self::slotViolation(slot: $slot, count: count($params), used: $used, variadic: $variadic);
            if ($message !== null) {
                return $message;
            }
            if ($slot !== null) {
                $used[$slot] = true;
            }
        }

        return self::missingRequired($required, $used);
    }

    /** @param list<ParamNode> $params
     * @return array{array<string, int>, list<int>, bool}
     */
    private static function signature(array $params, ?ResourceBudget $budget): array
    {
        $names = [];
        $required = [];
        $variadic = false;
        foreach ($params as $slot => $param) {
            $budget?->checkpoint($param->span());
            $names[$param->name()] = $slot;
            if ($param->isVariadic()) {
                $variadic = true;
            } elseif ($param->default_() === null) {
                // A default preceding a required parameter is not optional.
                $required = range(0, $slot);
            }
        }

        return [$names, $required, $variadic];
    }

    /** @param array<int, true> $used */
    private static function slotViolation(?int $slot, int $count, array $used, bool $variadic): ?string
    {
        if ($slot === null) {
            return $variadic ? null : 'unknown named parameter';
        }
        if ($slot >= $count) {
            return $variadic ? null : 'too many arguments or placeholders';
        }
        if (isset($used[$slot])) {
            return 'parameter already supplied';
        }

        return null;
    }

    /** @param list<int> $required
     * @param array<int, true> $used
     */
    private static function missingRequired(array $required, array $used): ?string
    {
        foreach ($required as $slot) {
            if (!isset($used[$slot])) {
                return 'missing required parameter';
            }
        }

        return null;
    }
}
