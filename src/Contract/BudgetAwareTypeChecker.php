<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Semantic\SymbolTable;

/**
 * Checks semantic rules using cooperative checkpoints.
 *
 * Preconditions: the budget, if present, belongs to this parse and bag.
 * Thread-safety: implementations follow the parent contract.
 * Side effects: may abort with ResourceExhausted and record a diagnostic.
 * Example: $checker->check(ast: $ast, symbols: $symbols, bag: $bag, budget: $budget);
 * References: SPEC-003 P3 and P4; ARFA 1.3.
 *
 * @api
 */
interface BudgetAwareTypeChecker extends TypeChecker
{
    #[\Override]
    public function check(Node $ast, SymbolTable $symbols, DiagnosticBag $bag, ?ResourceBudget $budget = null): void;
}
