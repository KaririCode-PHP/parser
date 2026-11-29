<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Semantic\SymbolTable;

/**
 * Optional semantic capability for target-language-specific checks.
 *
 * Preconditions: symbols and budget belong to the same parse.
 * Thread-safety: follows the parent contract.
 * Side effects: adds diagnostics and may abort on a resource limit.
 * Example: $checker->check(ast: $ast, symbols: $symbols, bag: $bag, targetVersion: PhpVersion::Php84).
 * References: SPEC-003; ARFA 1.3 P4.
 */
interface VersionAwareTypeChecker extends BudgetAwareTypeChecker
{
    #[\Override]
    public function check(Node $ast, SymbolTable $symbols, DiagnosticBag $bag, ?ResourceBudget $budget = null, PhpVersion $targetVersion = PhpVersion::Php85): void;
}
