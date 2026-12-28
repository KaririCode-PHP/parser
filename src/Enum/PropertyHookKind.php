<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// ── Property Hook Kind ───────────────────────────────────────────────
//
// ADR-003 §3.1. Three cases cover all PHP 8.4 property hook forms.

/**
 * The three forms of a PHP 8.4 property hook: get, get by reference and set.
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
 * use KaririCode\Parser\Core\AST\Decl\PropertyNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\PropertyHookKind;
 *
 * $source = '<?php class Order { public int $id { &get => $this->id; } }';
 * $property = (new PhpParser())->parse($source)->ast?->children()[0]->children()[0];
 * assert($property instanceof PropertyNode);
 * $hook = $property->hooks()[0];
 *
 * assert($hook->hookKind() === PropertyHookKind::GetByRef);
 * ```
 *
 * References: ADR-003 §3.1, SPEC-002. ARFA 1.3 E-003: a pure enum.
 *
 * @api
 */
enum PropertyHookKind
{
    case Get;

    /// &get — returns reference to backing field.
    case GetByRef;

    case Set;
}
