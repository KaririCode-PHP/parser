<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * What a name is bound to in a scope: a variable, function, class-like, constant, namespace, parameter, import or label.
 *
 * Preconditions: none.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NameBinder;
 * use KaririCode\Parser\Enum\BindingKind;
 *
 * $ast = (new PhpParser())->parse('<?php class Order {}')->ast;
 * assert($ast !== null);
 *
 * $symbols = (new NameBinder())->bind($ast, new DiagnosticBag());
 *
 * assert($symbols->resolve('Order') === BindingKind::Class_);
 * ```
 *
 * References: SymbolTable; ADR-004. ARFA 1.3 E-003: a pure enum, since the value never leaves the process.
 *
 * @api
 */
enum BindingKind
{
    case Variable;
    case Function_;
    case Class_;
    case Interface_;
    case Trait_;
    case Enum_;
    case Constant;
    case Namespace_;
    case Parameter;
    case UseImport;
    case Label;
}
