<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Semantic\SymbolTable;

/**
 * Returns a symbol table using cooperative checkpoints.
 *
 * Preconditions: the budget, if present, belongs to this parse and bag.
 * Thread-safety: implementations follow the parent contract.
 * Side effects: may abort with ResourceExhausted and record a diagnostic.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Parser\ResourceBudget;
 * use KaririCode\Parser\Core\Semantic\NameBinder;
 * use KaririCode\Parser\Enum\BindingKind;
 * use KaririCode\Parser\ValueObject\ResourceLimits;
 *
 * $ast = (new PhpParser())->parse('<?php class Order {}')->ast;
 * assert($ast !== null);
 * $bag = new DiagnosticBag();
 * $budget = new ResourceBudget(new ResourceLimits(maxDurationMs: 2000), $bag);
 *
 * $symbols = (new NameBinder())->bind($ast, $bag, $budget);
 * assert($symbols->resolve('Order') === BindingKind::Class_);
 * ```
 *
 * References: SPEC-003 P3 and P4; ARFA 1.3.
 *
 * @api
 */
interface BudgetAwareBinder extends Binder
{
    #[\Override]
    public function bind(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget = null): SymbolTable;
}
