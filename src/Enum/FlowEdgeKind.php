<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * Statement-level control transfers.
 *
 * Preconditions: endpoints belong to the same graph.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
 * use KaririCode\Parser\Enum\FlowEdgeKind;
 *
 * $ast = (new PhpParser())->parse('<?php if ($paid) { ship(); }')->ast;
 * assert($ast instanceof BlockNode);
 *
 * $graph = ControlFlowBuilder::build($ast);
 * assert($graph !== null);
 * $kinds = [];
 * foreach (array_keys($graph->vertices) as $vertex) {
 *     foreach ($graph->successors($vertex) as $edge) {
 *         $kinds[] = $edge['kind'];
 *     }
 * }
 *
 * assert(in_array(FlowEdgeKind::TrueBranch, $kinds, true));
 * assert(in_array(FlowEdgeKind::FalseBranch, $kinds, true));
 * ```
 *
 * References: structured control-flow graphs.
 *
 * @experimental
 */
enum FlowEdgeKind
{
    case Next;
    case TrueBranch;
    case FalseBranch;
    case Iterate;
    case Exhausted;
    case CaseMatch;
    case CaseMiss;
    case Break_;
    case Continue_;
    case Return_;
    case Throw_;
    case Exception;
    case CatchMatch;
    case CatchMiss;
    case FinallyEnter;
    case Exit_;
}
