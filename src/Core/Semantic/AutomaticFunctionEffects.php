<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\AST\Stmt\NopNode;
use KaririCode\Parser\Core\AST\Stmt\ReturnNode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\NodeKind;

/**
 * Infers complete summaries for bounded linear and acyclic PHP function bodies.
 *
 * Preconditions: compiler-valid declaration, no ambient/destructor effects;
 * caller uses compatible initialized arguments and certified function identity.
 * Thread-safety: stateless.
 * Side effects: none; never executes the function.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\FunctionNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AutomaticFunctionEffects;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $code = '<?php function keep(string $sku) { return $sku; }';
 * $function = (new PhpParser())->parse($code)->ast?->children()[0];
 * assert($function instanceof FunctionNode);
 *
 * $summary = AutomaticFunctionEffects::infer($function);
 * assert($summary !== null && $summary->returnArgument === 0);
 * assert($summary->returnType->contains(AbstractTypeKind::String_));
 * ```
 *
 * References: compositional abstract interpretation and effect summaries.
 *
 * @experimental
 */
final class AutomaticFunctionEffects
{
    private const int MAX_STATEMENTS = 64;

    /** @param array<string, FunctionEffectSummary> $known Certified global summaries. */
    public static function infer(FunctionNode|MethodNode $function, array $known = []): ?FunctionEffectSummary
    {
        $frame = FunctionInferenceFrame::fromParameters($function->params());

        return $frame === null ? null : self::inferFrame(function: $function, frame: $frame, calls: new TransitiveFunctionEffects($known));
    }

    public static function inferFrame(FunctionNode|MethodNode $function, FunctionInferenceFrame $frame, TransitiveFunctionEffects $calls): ?FunctionEffectSummary
    {
        $body = self::supportedBody($function);

        if ($body === null) {
            return null;
        }

        $linear = self::linear(function: $function, body: $body, frame: $frame, calls: $calls);

        return $linear ?? (new ControlFlowFunctionEffects($calls))->infer(function: $function, body: $body, initial: $frame);
    }

    private static function linear(FunctionNode|MethodNode $function, BlockNode $body, FunctionInferenceFrame $frame, TransitiveFunctionEffects $calls): ?FunctionEffectSummary
    {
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

    public static function statement(ExpressionStmtNode $statement, FunctionInferenceFrame $frame, TransitiveFunctionEffects $calls): ?FunctionInferenceFrame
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
        $result = self::returnValue(function: $function, frame: $frame, returned: $returned, calls: $calls);

        return $result === null ? null : $result[0]->summary($result[1]);
    }

    /** @return array{FunctionInferenceFrame, InferredFunctionValue}|null */
    public static function returnValue(FunctionNode|MethodNode $function, FunctionInferenceFrame $frame, ?ReturnNode $returned, TransitiveFunctionEffects $calls): ?array
    {
        $node = $returned?->value();
        $result = $calls->evaluate($node, $frame);

        return $result !== null && FunctionSignatureTypes::acceptsReturn(declared: $function->returnType(), value: $result[1]->type, explicitValue: $node !== null) ? $result : null;
    }
}
