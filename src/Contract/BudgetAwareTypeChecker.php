<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Semantic\SymbolTable;

/** Optional cooperative resource-budget capability; legacy TypeChecker implementations remain valid. */
interface BudgetAwareTypeChecker extends TypeChecker
{
    public function check(Node $ast, SymbolTable $symbols, DiagnosticBag $bag, ?ResourceBudget $budget = null): void;
}
