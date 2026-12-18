<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
use KaririCode\Parser\Core\AST\Expr\StaticCallNode;

/**
 * Specializes receiver-independent method summaries on scalar value operands.
 *
 * Preconditions: certified resolved method and ordinary loaded declarations.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: infer a different return for true and false.
 * References: context-sensitive procedure summaries.
 *
 * @experimental
 */
final class MethodArgumentSpecialization
{
    public static function infer(ResolvedMethod $target, MethodCallNode|StaticCallNode $node, HeapFlowState $input): ?FunctionEffectSummary
    {
        $types = [];
        $values = new PhpArrayValues(new PhpExpressionTypes());

        foreach ($node->arguments() as $argument) {
            if (PhpExpressionTypes::localName($argument) === null && !$argument instanceof LiteralNode) {
                return null;
            }

            $cell = $values->cell($argument, $input);

            if ($cell === null || !FunctionParameterEffect::scalar($cell->type)) {
                return null;
            }

            $types[] = $cell->type;
        }

        $frame = FunctionInferenceFrame::fromParameters($target->declaration->params(), $types);

        return $frame === null ? null : AutomaticFunctionEffects::inferFrame(
            function: $target->declaration,
            frame: $frame,
            calls: new TransitiveFunctionEffects([], new SpecializedFunctionEffects([], [])),
        );
    }
}
