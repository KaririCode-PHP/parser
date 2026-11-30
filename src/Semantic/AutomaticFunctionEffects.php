<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\FunctionNode;
use KaririCode\Parser\AST\Decl\MethodNode;
use KaririCode\Parser\AST\Expr\AssignNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\AST\Stmt\NopNode;
use KaririCode\Parser\AST\Stmt\ReturnNode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\NodeKind;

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

    public static function infer(FunctionNode|MethodNode $function): ?FunctionEffectSummary
    {
        $body = self::supportedBody($function);
        $frame = FunctionInferenceFrame::fromParameters($function->params());

        if ($body === null || $frame === null) {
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

    public static function supportedBody(FunctionNode|MethodNode $function): ?BlockNode
    {
        $body = $function->body();

        if ($function->returnsRef() || !$body instanceof BlockNode || count($body->statements()) > self::MAX_STATEMENTS) {
            return null;
        }

        return self::ordinaryBody($body) ? $body : null;
    }

    /** Even unreachable yield changes the callable into a generator. */
    private static function ordinaryBody(BlockNode $body): bool
    {
        $pending = [$body];
        $remaining = 512;

        while ($pending !== []) {
            $node = array_pop($pending);

            if (--$remaining < 0 || $node->kind() === NodeKind::Yield_ || $node->kind() === NodeKind::YieldFrom) {
                return false;
            }

            foreach ($node->children() as $child) {
                $pending[] = $child;
            }

            if (count($pending) > $remaining) {
                return false;
            }
        }

        return true;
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

    private static function finish(FunctionNode|MethodNode $function, FunctionInferenceFrame $frame, ?ReturnNode $returned): ?FunctionEffectSummary
    {
        $node = $returned?->value();
        $value = $frame->value($node);

        if ($value === null || !FunctionSignatureTypes::acceptsReturn(declared: $function->returnType(), value: $value->type, explicitValue: $node !== null)) {
            return null;
        }

        return $frame->summary($value);
    }
}
