<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Stmt\ReturnNode;

/**
 * Return site and previously accumulated normal outcomes.
 *
 * Preconditions: both outcomes belong to the same invocation.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\FunctionCallResult;
 * use KaririCode\Parser\Core\Semantic\HeapCell;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Core\Semantic\ReceiverFlowReturn;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $result = new FunctionCallResult(
 *     state: HeapFlowState::empty(),
 *     cell: new HeapCell(AbstractType::of(AbstractTypeKind::True_), PointsToSet::nonHeap()),
 *     keys: null,
 *     mayThrow: false,
 * );
 *
 * // a null node stands for the implicit return at the end of the body
 * $return = new ReceiverFlowReturn(node: null, result: $result);
 *
 * assert($return->node === null && $return->result === $result);
 * ```
 *
 * References: abstract control-flow joins.
 *
 * @experimental
 */
final readonly class ReceiverFlowReturn
{
    public function __construct(public ?ReturnNode $node, public ?FunctionCallResult $result) {}
}
