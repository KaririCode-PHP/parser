<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;

/**
 * Captures scalar positional method operands before receiver mutations.
 *
 * Preconditions: known compiler-valid declaration and no ambient effects.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: capture an integer setter argument.
 * References: PHP argument evaluation and value parameter semantics.
 *
 * @experimental
 */
final class ReceiverMethodArguments
{
    /** @return array<string, HeapCell>|null */
    public static function capture(Expr\MethodCallNode $call, MethodNode $method, HeapFlowState $input): ?array
    {
        return self::captureNodes(args: $call->arguments(), method: $method, input: $input);
    }

    /**
     * @param list<Node> $args
     * @return array<string, HeapCell>|null
     */
    public static function captureNodes(array $args, MethodNode $method, HeapFlowState $input): ?array
    {
        $params = $method->params();

        if (count($params) > 16 || count($params) !== count($args)) {
            return null;
        }

        $values = [];

        foreach ($params as $index => $param) {
            $cell = self::argument(param: $param, node: $args[$index], input: $input);

            if ($cell === null) {
                return null;
            }

            $values['$' . $param->name()] = $cell;
        }

        return $values;
    }

    /**
     * @param list<Node> $args
     * @return array<string, HeapCell>|null
     */
    public static function captureNested(array $args, MethodNode $method, ReceiverMethodFrame $frame, HeapFlowState $input): ?array
    {
        $params = $method->params();

        if (count($params) > 16 || count($params) !== count($args)) {
            return null;
        }

        $values = [];

        foreach ($params as $index => $param) {
            $cell = $frame->value($args[$index], $input);

            if ($cell === null || !self::accepts($param, $cell)) {
                return null;
            }

            $values['$' . $param->name()] = $cell;
        }

        return $values;
    }

    private static function accepts(ParamNode $param, HeapCell $cell): bool
    {
        $accepted = FunctionSignatureTypes::resolve($param->type());

        return self::supportedParameter($param) && $accepted !== null
            && FunctionParameterEffect::scalar($cell->type) && $cell->type->isSubtypeOf($accepted);
    }

    private static function supportedParameter(ParamNode $param): bool
    {
        return !$param->isByRef() && !$param->isVariadic() && $param->default_() === null && !$param->isPromoted();
    }

    private static function argument(ParamNode $param, Node $node, HeapFlowState $input): ?HeapCell
    {
        if (!self::supportedParameter($param)) {
            return null;
        }

        if (PhpExpressionTypes::localName($node) === null && !$node instanceof Expr\LiteralNode) {
            return null;
        }

        $cell = (new PhpArrayValues(new PhpExpressionTypes()))->cell($node, $input);

        return $cell !== null && self::accepts($param, $cell) ? $cell : null;
    }
}
