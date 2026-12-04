<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Semantic\SymbolTable;

/**
 * Returns a symbol table using cooperative checkpoints.
 *
 * Preconditions: the budget, if present, belongs to this parse and bag.
 * Thread-safety: implementations follow the parent contract.
 * Side effects: may abort with ResourceExhausted and record a diagnostic.
 * Example: $binder->bind($ast, $bag, $budget);
 * References: SPEC-003 P3 and P4; ARFA 1.3.
 *
 * @api
 */
interface BudgetAwareBinder extends Binder
{
    #[\Override]
    public function bind(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget = null): SymbolTable;
}
