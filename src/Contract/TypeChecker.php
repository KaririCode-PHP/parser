<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Semantic\SymbolTable;

/**
 * The type-checking pass: applies the rules of PHP 8.4 for hooked
 * properties and related constructs to a bound tree.
 *
 * Preconditions: `$symbols` comes from binding the same tree.
 *
 * Thread-safety: an implementation keeps no state between calls.
 *
 * Side effects: adds diagnostics to the bag.
 *
 * Example:
 *
 *     (new PhpTypeChecker())->check($result->ast, $symbols, $result->diagnostics);
 *
 * References: ADR-003, SPEC-002; PassKind::TypeCheck. ARFA 1.3 P4: passes
 * behind contracts.
 *
 * @api
 */
interface TypeChecker
{
    public function check(Node $ast, SymbolTable $symbols, DiagnosticBag $bag): void;
}
