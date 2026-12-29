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
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Parser\ResourceBudget;
 * use KaririCode\Parser\Core\Semantic\NameBinder;
 * use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
 * use KaririCode\Parser\ValueObject\ResourceLimits;
 *
 * $code = '<?php class Order { public readonly int $id { get => 7; } }';
 * $ast = (new PhpParser())->parse($code)->ast;
 * assert($ast !== null);
 * $bag = new DiagnosticBag();
 * $budget = new ResourceBudget(new ResourceLimits(maxDurationMs: 2000), $bag);
 *
 * (new PhpTypeChecker())->check($ast, (new NameBinder())->bind($ast, $bag), $bag, $budget);
 * assert($bag->errors()[0]->code === DiagnosticCode::READONLY_WITH_HOOK);
 * ```
 *
 * References: SPEC-003 P3 and P4; ARFA 1.3.
 *
 * @api
 */
interface BudgetAwareTypeChecker extends TypeChecker
{
    #[\Override]
    public function check(Node $ast, SymbolTable $symbols, DiagnosticBag $bag, ?ResourceBudget $budget = null): void;
}
