<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;

/**
 * Refines initialized symbolic scalar locals without changing entry contracts.
 *
 * Preconditions: by-value scalar specialization and native predicate identity.
 * Thread-safety: stateless.
 * Side effects: none; unsupported conditions reject the specialized summary.
 * Example: narrow an int|string argument on is_int.
 * References: predicate abstraction and conditional symbolic interpretation.
 *
 * @experimental
 */
final class SymbolicPredicateRefinement
{
    /** @return list<FunctionInferenceFrame>|null */
    public static function branch(Node $node, FunctionInferenceFrame $frame, bool $truth): ?array
    {
        if (!self::initialized($node, $frame)) {
            return null;
        }

        $environment = (new PredicateRefiner())->refine(node: $node, input: $frame->predicateEnvironment(), truth: $truth);

        if ($environment === null) {
            return [];
        }

        return $environment->isQuarantined() ? null : [$frame->withPredicateEnvironment($environment)];
    }

    private static function initialized(Node $node, FunctionInferenceFrame $frame): bool
    {
        $pending = [$node];
        $budget = 128;

        while ($pending !== []) {
            $current = array_pop($pending);

            if (--$budget < 0) {
                return false;
            }

            if ($current instanceof VariableNode && !self::knownScalar($current, $frame)) {
                return false;
            }

            $pending = [...$pending, ...$current->children()];
        }

        return true;
    }

    private static function knownScalar(VariableNode $node, FunctionInferenceFrame $frame): bool
    {
        $value = $frame->value($node);

        return $value !== null && FunctionParameterEffect::scalar($value->type);
    }
}
