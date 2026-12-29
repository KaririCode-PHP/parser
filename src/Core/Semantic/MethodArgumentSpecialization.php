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
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\MethodNode;
 * use KaririCode\Parser\Core\AST\Expr\StaticCallNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\MethodArgumentSpecialization;
 * use KaririCode\Parser\Core\Semantic\ResolvedMethod;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $source = '<?php class Fee { static function late(bool $paid): int { if ($paid) { return 0; }'
 *     . ' return 500; } } Fee::late(true);';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast !== null);
 * [$class, $statement] = $ast->children();
 * $method = $class->children()[0];
 * $call = $statement->children()[0];
 * assert($method instanceof MethodNode && $call instanceof StaticCallNode);
 *
 * $summary = MethodArgumentSpecialization::infer(
 *     new ResolvedMethod('fee', $method, 'fee'),
 *     $call,
 *     HeapFlowState::empty(),
 * );
 *
 * assert($summary?->returnType->equivalent(AbstractType::of(AbstractTypeKind::Integer)) === true);
 * ```
 *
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
