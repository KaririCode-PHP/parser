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
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\FunctionNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\FunctionInferenceFrame;
 * use KaririCode\Parser\Core\Semantic\SymbolicPredicateRefinement;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $source = '<?php function f(int|string $id) { \is_int($id); }';
 * $function = (new PhpParser())->parse($source)->ast?->children()[0];
 * assert($function instanceof FunctionNode);
 * $test = $function->body()?->children()[0]->children()[0];
 * $frame = FunctionInferenceFrame::fromParameters($function->params());
 * assert($test !== null && $frame !== null);
 *
 * $branches = SymbolicPredicateRefinement::branch($test, $frame, truth: true);
 * assert($branches !== null && count($branches) === 1);
 *
 * $integer = AbstractType::of(AbstractTypeKind::Integer);
 * assert($branches[0]->predicateEnvironment()->typeOf('$id')->equivalent($integer));
 * ```
 *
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

            array_push($pending, ...$current->children());
        }

        return true;
    }

    private static function knownScalar(VariableNode $node, FunctionInferenceFrame $frame): bool
    {
        $value = $frame->value($node);

        return $value !== null && FunctionParameterEffect::scalar($value->type);
    }
}
