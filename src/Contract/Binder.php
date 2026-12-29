<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Semantic\SymbolTable;

/**
 * The name-resolution pass: walks a syntax tree and returns a table of the
 * symbols it declares.
 *
 * NameBinder closes each scope when it leaves it, so the table a caller gets
 * answers only for the global scope: resolve() finds the class-like
 * declarations, functions and imports outside a namespace, resolveTyped()
 * the constants too. After `namespace App; class Order {}`, resolve('Order')
 * is null: read what a namespace, a class or a function declares from the
 * tree.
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
 *
 * $namespaced = (new PhpParser())->parse('<?php namespace App; class Order {}');
 * assert($namespaced->ast !== null);
 * assert($binder->bind($namespaced->ast, $namespaced->diagnostics)->resolve('Order') === null);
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
