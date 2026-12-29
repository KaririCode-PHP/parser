<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Expr\UnaryNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\AST\Stmt\NopNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Tests feasibility of side-effect-free scalar receiver conditions.
 *
 * Preconditions: reads are certified by the receiver frame.
 * Thread-safety: stateless.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\DeclaredPropertyResolver;
 * use KaririCode\Parser\Core\Semantic\HeapCell;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Core\Semantic\ReceiverBranchCondition;
 * use KaririCode\Parser\Core\Semantic\ReceiverMethodFrame;
 * use KaririCode\Parser\Enum\FlowEdgeKind;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $object = new HeapCell(
 *     AbstractType::exactObject('Order'),
 *     PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'checkout.php:12')),
 * );
 * $source = '<?php class Order { public bool $paid; }';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $properties = DeclaredPropertyResolver::fromGlobalBlock($ast);
 * assert($properties !== null);
 * $frame = new ReceiverMethodFrame('$order', $object, $properties, parameters: []);
 *
 * // straight-line code keeps the one frame it came with
 * $next = ReceiverBranchCondition::refine(null, $frame, HeapFlowState::empty(), FlowEdgeKind::Next);
 *
 * assert($next === [$frame]);
 * ```
 *
 * References: PHP truthiness and abstract interpretation.
 *
 * @experimental
 */
final class ReceiverBranchCondition
{
    /** @return array{?ReceiverMethodFrame}|null Null is unsupported; [null] is impossible. */
    public static function refine(?Node $node, ReceiverMethodFrame $frame, HeapFlowState $input, FlowEdgeKind $kind): ?array
    {
        if ($kind === FlowEdgeKind::Next) {
            return self::linear($node) ? [$frame] : null;
        }

        if ($node === null || ($kind !== FlowEdgeKind::TrueBranch && $kind !== FlowEdgeKind::FalseBranch)) {
            return null;
        }

        $truth = $kind === FlowEdgeKind::TrueBranch;

        if (self::propertyCondition($node)) {
            $possible = self::possible(node: $node, frame: $frame, input: $input, truth: $truth);

            return $possible === null ? null : [$possible ? $frame : null];
        }

        return self::parameterPredicate(node: $node, frame: $frame, input: $input, truth: $truth);
    }

    private static function linear(?Node $node): bool
    {
        return $node === null || $node instanceof NopNode || $node instanceof ExpressionStmtNode;
    }

    private static function propertyCondition(Node $node): bool
    {
        return $node instanceof Expr\PropertyAccessNode
            || ($node instanceof UnaryNode && $node->operator() === TokenKind::BoolNot && $node->operand() instanceof Expr\PropertyAccessNode);
    }

    /** @return array{?ReceiverMethodFrame}|null */
    private static function parameterPredicate(Node $node, ReceiverMethodFrame $frame, HeapFlowState $input, bool $truth): ?array
    {
        if (!self::initialized(node: $node, frame: $frame, input: $input)) {
            return null;
        }

        $types = (new PredicateRefiner())->refine(node: $node, input: $frame->parameterTypes(), truth: $truth);

        if ($types === null) {
            return [null];
        }

        return $types->isQuarantined() ? null : [$frame->withParameterTypes($types)];
    }

    private static function initialized(Node $node, ReceiverMethodFrame $frame, HeapFlowState $input): bool
    {
        $pending = [$node];
        $remaining = 64;

        while ($pending !== []) {
            $current = array_pop($pending);

            if (--$remaining < 0 || !self::validOperand(node: $current, frame: $frame, input: $input)) {
                return false;
            }

            array_push($pending, ...$current->children());
        }

        return true;
    }

    private static function validOperand(Node $node, ReceiverMethodFrame $frame, HeapFlowState $input): bool
    {
        if ($node instanceof Expr\VariableNode) {
            $name = PhpExpressionTypes::localName($node);

            return $name !== null && $frame->hasParameter($name);
        }

        if ($node instanceof Expr\LiteralNode) {
            return $frame->value($node, $input) !== null;
        }

        return !$node instanceof Expr\PropertyAccessNode;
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
