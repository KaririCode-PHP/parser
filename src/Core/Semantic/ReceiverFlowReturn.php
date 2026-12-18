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
 * Example: join a second early return with the first.
 * References: abstract control-flow joins.
 *
 * @experimental
 */
final readonly class ReceiverFlowReturn
{
    public function __construct(public ?ReturnNode $node, public ?FunctionCallResult $result) {}
}
