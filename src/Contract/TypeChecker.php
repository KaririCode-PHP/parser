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
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NameBinder;
 * use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
 *
 * $code = '<?php class Order { public readonly int $id { get => 7; } }';
 * $ast = (new PhpParser())->parse($code)->ast;
 * assert($ast !== null);
 * $bag = new DiagnosticBag();
 * $symbols = (new NameBinder())->bind($ast, $bag);
 *
 * (new PhpTypeChecker())->check($ast, $symbols, $bag);
 * assert($bag->errors()[0]->code === DiagnosticCode::READONLY_WITH_HOOK);
 * ```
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
