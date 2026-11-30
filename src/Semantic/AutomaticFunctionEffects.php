<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\FunctionNode;
use KaririCode\Parser\AST\Decl\MethodNode;
use KaririCode\Parser\AST\Expr\AssignNode;
use KaririCode\Parser\AST\Expr\FunctionCallNode;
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

    /** @param array<string, FunctionEffectSummary> $known Certified global summaries. */
    public static function infer(FunctionNode|MethodNode $function, array $known = []): ?FunctionEffectSummary
    {
        $body = self::supportedBody($function);
        $frame = FunctionInferenceFrame::fromParameters($function->params());

        if ($body === null || $frame === null) {
            return null;
        }

        $calls = new TransitiveFunctionEffects($known);

        foreach ($body->statements() as $statement) {
            if ($statement instanceof ReturnNode) {
                return self::finish(function: $function, frame: $frame, returned: $statement, calls: $calls);
            }

            if ($statement instanceof NopNode) {
                continue;
            }

            $frame = $statement instanceof ExpressionStmtNode ? self::statement(statement: $statement, frame: $frame, calls: $calls) : null;

            if ($frame === null) {
                return null;
            }
        }

        return self::finish(function: $function, frame: $frame, returned: null, calls: $calls);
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

    private static function statement(ExpressionStmtNode $statement, FunctionInferenceFrame $frame, TransitiveFunctionEffects $calls): ?FunctionInferenceFrame
    {
        $expression = $statement->expression();

        if ($expression instanceof FunctionCallNode) {
            return $calls->evaluate($expression, $frame)[0] ?? null;
        }

        if (!$expression instanceof AssignNode || $expression->operator() !== TokenKind::Assign) {
            return null;
        }

        $name = PhpExpressionTypes::localName($expression->target());
        $result = $calls->evaluate($expression->value(), $frame);

        return $name === null || $result === null ? null : $result[0]->assign($name, $result[1]);
    }

    private static function finish(FunctionNode|MethodNode $function, FunctionInferenceFrame $frame, ?ReturnNode $returned, TransitiveFunctionEffects $calls): ?FunctionEffectSummary
    {
        $node = $returned?->value();
        $result = $calls->evaluate($node, $frame);

        if ($result === null || !FunctionSignatureTypes::acceptsReturn(declared: $function->returnType(), value: $result[1]->type, explicitValue: $node !== null)) {
            return null;
        }

        return $result[0]->summary($result[1]);
    }
}
