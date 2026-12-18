<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Pending path in a receiver method's acyclic CFG.
 *
 * Preconditions: vertex belongs to the validated conditional graph.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: two branches maintain separate receiver heap facts.
 * References: bounded path-sensitive abstract interpretation.
 *
 * @experimental
 */
final readonly class ReceiverFlowPath
{
    public function __construct(public int $vertex, public HeapFlowState $state, public ReceiverMethodFrame $frame) {}
}
