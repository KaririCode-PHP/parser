<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Semantic\SymbolTable;

/**
 * The name-resolution pass: walks a syntax tree and returns the symbols
 * it declares, scope by scope.
 *
 * Preconditions: the tree comes from the parser; diagnostics go to the bag
 * of the same parse.
 *
 * Thread-safety: an implementation keeps no state between calls.
 *
 * Side effects: adds diagnostics to the bag.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NameBinder;
 * use KaririCode\Parser\Enum\BindingKind;
 *
 * $result = (new PhpParser())->parse('<?php function orderTotal() {}');
 * assert($result->ast !== null);
 *
 * $binder = new NameBinder();
 * $symbols = $binder->bind($result->ast, $result->diagnostics);
 * assert($symbols->resolve('orderTotal') === BindingKind::Function_);
 * ```
 *
 * References: SPEC-003 §P4; PassKind::Bind. ARFA 1.3 P4: passes behind
 * contracts.
 *
 * @api
 */
interface Binder
{
    public function bind(Node $ast, DiagnosticBag $bag): SymbolTable;
}
