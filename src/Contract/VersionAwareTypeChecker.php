<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Semantic\SymbolTable;
use KaririCode\Parser\ValueObject\SemanticContext;

/**
 * Optional semantic capability for target-language-specific checks.
 *
 * Preconditions: symbols and budget belong to the same parse.
 * Thread-safety: follows the parent contract.
 * Side effects: adds diagnostics and may abort on a resource limit.
 * Example: $checker->checkForVersion(ast: $ast, symbols: $symbols, bag: $bag, context: $context).
 * References: SPEC-003; ARFA 1.3 P4.
 *
 * @api
 */
interface VersionAwareTypeChecker extends BudgetAwareTypeChecker
{
    public function checkForVersion(Node $ast, SymbolTable $symbols, DiagnosticBag $bag, SemanticContext $context): void;
}
