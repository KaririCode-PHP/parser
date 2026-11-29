<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Semantic\SymbolTable;

/** Optional cooperative resource-budget capability; legacy Binder implementations remain valid. */
interface BudgetAwareBinder extends Binder
{
    public function bind(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget = null): SymbolTable;
}
