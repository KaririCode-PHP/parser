<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\MethodCallNode;

/**
 * Receiver value and points-to facts at one direct call site.
 *
 * Preconditions: facts originate from converged incoming flow states;
 * null cell denotes an unproved receiver on at least one represented path.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: two allocation regions with a finite union of exact classes.
 * References: abstract receiver types and points-to analysis.
 *
 * @experimental
 */
final readonly class ReceiverFlowFact
{
    public function __construct(public MethodCallNode $site, public ?HeapCell $cell) {}

    public function join(self $other): self
    {
        $cell = $this->cell === null || $other->cell === null ? null : $this->cell->join($other->cell);

        return new self($this->site, $cell);
    }
}
