<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\FunctionNode;
use KaririCode\Parser\AST\Expr\AssignNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\AST\Stmt\NopNode;
use KaririCode\Parser\AST\Stmt\ReturnNode;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Infers complete summaries for a bounded straight-line PHP function subset.
 *
 * Preconditions: compiler-valid declaration, no ambient/destructor effects;
 * caller uses compatible initialized arguments and certified function identity.
 * Thread-safety: stateless.
 * Side effects: none; never executes the function.
 * Example: infer a scalar return or by-value argument projection.
 * References: compositional abstract interpretation and effect summaries.
 */
final class AutomaticFunctionEffects
{
    private const int MAX_STATEMENTS = 64;

    public static function infer(FunctionNode $function): ?FunctionEffectSummary
    {
        $body = $function->body();

        if ($function->returnsRef() || !$body instanceof BlockNode || count($body->statements()) > self::MAX_STATEMENTS) {
            return null;
        }

        $frame = FunctionInferenceFrame::fromParameters($function->params());

        if ($frame === null) {
            return null;
        }

        foreach ($body->statements() as $statement) {
            if ($statement instanceof ReturnNode) {
                return self::finish(function: $function, frame: $frame, returned: $statement);
            }

            if ($statement instanceof NopNode) {
                continue;
            }

            $frame = $statement instanceof ExpressionStmtNode ? self::assignment($statement, $frame) : null;

            if ($frame === null) {
                return null;
            }
        }

        return self::finish(function: $function, frame: $frame, returned: null);
    }

    private static function assignment(ExpressionStmtNode $statement, FunctionInferenceFrame $frame): ?FunctionInferenceFrame
    {
        $expression = $statement->expression();

        if (!$expression instanceof AssignNode || $expression->operator() !== TokenKind::Assign) {
            return null;
        }

        $name = PhpExpressionTypes::localName($expression->target());
        $value = $frame->value($expression->value());

        return $name === null || $value === null ? null : $frame->assign($name, $value);
    }

    private static function finish(FunctionNode $function, FunctionInferenceFrame $frame, ?ReturnNode $returned): ?FunctionEffectSummary
    {
        $node = $returned?->value();
        $value = $frame->value($node);

        if ($value === null || !FunctionSignatureTypes::acceptsReturn(declared: $function->returnType(), value: $value->type, explicitValue: $node !== null)) {
            return null;
        }

        return $frame->summary($value);
    }
}
