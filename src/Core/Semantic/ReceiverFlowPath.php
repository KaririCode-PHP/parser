<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Pending path in a receiver method's acyclic CFG.
 *
 * Preconditions: vertex belongs to the validated conditional graph.
 * Thread-safety: immutable.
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
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Core\Semantic\ReceiverFlowPath;
 * use KaririCode\Parser\Core\Semantic\ReceiverMethodFrame;
 *
 * $object = new HeapCell(AbstractType::exactObject('Order'), PointsToSet::unknown());
 * $ast = (new PhpParser())->parse('<?php class Order {}')->ast;
 * assert($ast instanceof BlockNode);
 * $properties = DeclaredPropertyResolver::fromGlobalBlock($ast);
 * assert($properties !== null);
 * $frame = new ReceiverMethodFrame('$order', $object, $properties, parameters: []);
 *
 * $path = new ReceiverFlowPath(vertex: 3, state: HeapFlowState::empty(), frame: $frame);
 *
 * assert($path->vertex === 3 && $path->frame->objectCell() === $object);
 * ```
 *
 * References: bounded path-sensitive abstract interpretation.
 *
 * @experimental
 */
final readonly class ReceiverFlowPath
{
    public function __construct(public int $vertex, public HeapFlowState $state, public ReceiverMethodFrame $frame) {}
}
