<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Token\TokenCursor;

/**
 * The lexical pass: turns source text into a cursor over tokens, reporting
 * lexical errors as diagnostics instead of throwing.
 *
 * Preconditions: `$source` is PHP source, starting in inline-HTML mode until
 * the first open tag.
 *
 * Thread-safety: a lexer instance serves one stream at a time.
 *
 * Side effects: adds diagnostics to the bag, when one is given.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Lexer\PhpLexer;
 * use KaririCode\Parser\Enum\TokenKind;
 *
 * $bag = new DiagnosticBag();
 * $cursor = (new PhpLexer())->stream('<?php $total = 10;', $bag);
 *
 * assert($cursor->consume()->kind === TokenKind::OpenTag);
 * assert($cursor->consume()->lexeme === '$total');
 * assert($bag->isEmpty());
 * ```
 *
 * References: ADR-005; SPEC-001 §4.1. ARFA 1.3 P4: passes behind contracts.
 *
 * @api
 */
interface Lexer
{
    public function stream(string $source, ?DiagnosticBag $bag = null): TokenCursor;
}
