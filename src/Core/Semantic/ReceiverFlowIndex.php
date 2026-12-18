<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Extracts exact receiver alternatives from a completed heap-flow analysis.
 *
 * Preconditions: graph and states refer to the same original AST; no partial
 * solver results. Only direct calls with simple operands are inspected.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: a receiver assigned a different class on each branch.
 * References: flow-sensitive call graph construction.
 *
 * @experimental
 */
final readonly class ReceiverFlowIndex
{
    /** @param array<int, ReceiverFlowFact> $facts */
    private function __construct(private array $facts) {}

    /** @param array<int, HeapFlowState> $states */
    public static function fromStates(ControlFlowGraph $graph, array $states): self
    {
        /** @var array<int, ReceiverFlowFact> $facts Psalm loses the type of an array a loop joins into (E-077). */
        $facts = [];

        foreach ($states as $vertex => $state) {
            $call = self::direct($graph->vertices[$vertex] ?? null);

            if ($call === null) {
                continue;
            }

            $id = spl_object_id($call);
            $fact = new ReceiverFlowFact($call, self::cell($call, $state));
            $facts[$id] = isset($facts[$id]) ? $facts[$id]->join($fact) : $fact;
        }

        return new self($facts);
    }

    public function cellOf(Expr\MethodCallNode $node): ?HeapCell
    {
        $fact = $this->facts[spl_object_id($node)] ?? null;

        return $fact !== null && $fact->site === $node ? $fact->cell : null;
    }

    private static function direct(?Node $node): ?Expr\MethodCallNode
    {
        $expression = match (true) {
            $node instanceof Stmt\ExpressionStmtNode => $node->expression(),
            $node instanceof Stmt\ReturnNode => $node->value(),
            default => null,
        };

        if ($expression instanceof Expr\AssignNode && $expression->operator() === TokenKind::Assign && PhpExpressionTypes::localName($expression->target()) !== null) {
            $expression = $expression->value();
        }

        return $expression instanceof Expr\MethodCallNode ? $expression : null;
    }

    private static function cell(Expr\MethodCallNode $call, HeapFlowState $state): ?HeapCell
    {
        $local = PhpExpressionTypes::localName($call->object());

        if ($local === null || $state->isInvalidated() || !self::simpleArguments($call)) {
            return null;
        }

        $type = $state->types->typeOf($local);
        $classes = $type->exactClasses();

        if (!$type->isSubtypeOf(AbstractType::of(Kind::Object_)) || $classes === null || count($classes) > 16) {
            return null;
        }

        return new HeapCell($type, $state->points->pointsTo($local));
    }

    private static function simpleArguments(Expr\MethodCallNode $call): bool
    {
        if ($call->isNullSafe() || $call->nameExpression() !== null || count($call->arguments()) > 16) {
            return false;
        }

        foreach ($call->arguments() as $argument) {
            if (PhpExpressionTypes::localName($argument) === null && !$argument instanceof Expr\LiteralNode) {
                return false;
            }

            if ($argument instanceof Expr\LiteralNode && $argument->literalKind() === TokenKind::LiteralEncapsedString) {
                return false;
            }
        }

        return true;
    }
}
