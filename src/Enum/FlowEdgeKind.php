<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * Statement-level control transfers.
 *
 * Preconditions: endpoints belong to the same graph.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: FlowEdgeKind::TrueBranch.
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
