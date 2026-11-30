<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Expr\UnaryNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\AST\Stmt\NopNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Tests feasibility of side-effect-free scalar receiver conditions.
 *
 * Preconditions: reads are certified by the receiver frame.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: an initialized false property excludes the true edge.
 * References: PHP truthiness and abstract interpretation.
 */
final class ReceiverBranchCondition
{
    public static function allowed(?Node $node, ReceiverMethodFrame $frame, HeapFlowState $input, FlowEdgeKind $kind): ?bool
    {
        if ($kind === FlowEdgeKind::Next) {
            return $node === null || $node instanceof NopNode || $node instanceof ExpressionStmtNode ? true : null;
        }

        if ($node === null || ($kind !== FlowEdgeKind::TrueBranch && $kind !== FlowEdgeKind::FalseBranch)) {
            return null;
        }

        return self::possible(node: $node, frame: $frame, input: $input, truth: $kind === FlowEdgeKind::TrueBranch);
    }

    private static function possible(Node $node, ReceiverMethodFrame $frame, HeapFlowState $input, bool $truth): ?bool
    {
        if ($node instanceof UnaryNode && $node->operator() === TokenKind::BoolNot) {
            $node = $node->operand();
            $truth = !$truth;
        }

        $cell = $frame->value($node, $input);

        if ($cell === null || !FunctionParameterEffect::scalar($cell->type)) {
            return null;
        }

        return self::typePossible($cell->type, $truth);
    }

    private static function typePossible(AbstractType $type, bool $truth): bool
    {
        if ($type->isSubtypeOf(AbstractType::of(Kind::True_))) {
            return $truth;
        }

        if ($type->isSubtypeOf(AbstractType::of(Kind::False_, Kind::Null_))) {
            return !$truth;
        }

        return true;
    }
}
