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
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\HeapCell;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Core\Semantic\ReceiverFlowFact;
 *
 * $call = (new PhpParser())->parse('<?php $gateway->pay();')->ast?->children()[0]->children()[0];
 * assert($call instanceof MethodCallNode);
 * $fact = static fn (string $class): ReceiverFlowFact => new ReceiverFlowFact(
 *     $call,
 *     new HeapCell(AbstractType::exactObject($class), PointsToSet::unknown()),
 * );
 *
 * $either = $fact('Card')->join($fact('Pix'));
 *
 * assert($either->cell?->type->exactClasses() === ['card', 'pix']);
 * ```
 *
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
