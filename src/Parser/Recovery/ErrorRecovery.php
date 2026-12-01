<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser\Recovery;

use KaririCode\Parser\AST\ErrorNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Grammar\PhpGrammar;
use KaririCode\Parser\Token\TokenCursor;

// ── Error Recovery ───────────────────────────────────────────────────
//
// ADR-002. Three phases, budget-bounded:
//   1. Single-edit repair probes at token level:
//      delete — the NEXT token is the expected one;
//      insert — the offending token starts a new line and can begin a
//               statement (the classic missing ";" case).
//      A probe also requires N_SHIFTS error-free tokens after the edit.
//   2. Panic-mode synchronisation to the statement set.
//   3. The caller keeps the returned ErrorNode in the AST.
//
// This is NOT the CPCT+ algorithm: CPCT+ searches LR parser
// configurations for the complete set of minimum-cost repair sequences.
// Only its acceptance criterion is borrowed: Corchuelo et al.'s
// N_shifts = 3, as used in Diekmann & Tratt, "Don't Panic! Better,
// Fewer, Syntax Errors for LR Parsers", ECOOP 2020 (LIPIcs 166).

/**
 * Recovers from a syntax error: first a one-token repair (delete the
 * offending token, or insert the expected one before it) accepted when the
 * next three tokens parse, then panic mode to the next statement boundary.
 * It reports the error and returns the ErrorNode the caller keeps in the
 * tree.
 *
 * Preconditions: one instance per parse; the budget (50 by default, from
 * ParseConfig) bounds the repair probes, and an exhausted budget leaves
 * panic mode only.
 *
 * Thread-safety: holds the remaining budget; one parse at a time.
 *
 * Side effects: advances the cursor; reports the error, and a hint for each
 * repair, to the bag.
 *
 * Example:
 *
 *     $node = $recovery->recover(cursor: $cursor, bag: $bag, code: DiagnosticCode::UNEXPECTED_TOKEN, expected: [TokenKind::Semicolon]);
 *
 * References: ADR-002; Diekmann and Tratt, "Don't Panic! Better, Fewer,
 * Syntax Errors for LR Parsers", ECOOP 2020. ARFA 1.3 P5: every repair is
 * reported.
 */
final class ErrorRecovery
{
    private const int N_SHIFTS       = 3;
    private const int CASCADE_WINDOW = 10;

    private int $budget;

    private readonly PhpGrammar $grammar;

    /**
     * Statements, and expressions, nest at most this deep. Deeper input is
     * hostile or generated: its tree would also exhaust the C stack when
     * PHP frees it.
     */
    public const int MAX_DEPTH = 1024;

    public function __construct(int $budget = 50)
    {
        $this->budget  = $budget;
        $this->grammar = new PhpGrammar();
    }

    /** @param list<TokenKind> $expected the kinds that would have been accepted */
    public function recover(TokenCursor $cursor, DiagnosticBag $bag, int $code, array $expected = []): ErrorNode
    {
        $token = $cursor->current();
        $names = implode('|', array_map(static fn(TokenKind $k): string => $k->name, $expected));

        $bag->error(
            code: $code,
            pass: PassKind::Parse,
            message: "Expected {$names}, got '{$token->lexeme}'",
            span: $token->span,
        );
        $bag->suppressCascade(self::CASCADE_WINDOW, $code);

        // Leave enclosing delimiters for the caller instead of deleting them.
        if ($this->budget > 0 && $expected !== [] && !SynchronizationSet::isStatementBoundary($token->kind)) {
            --$this->budget;

            if ($this->probeDelete($cursor, $expected)) {
                $deleted = $cursor->consume();
                $bag->hint(code: DiagnosticCode::CPCT_REPAIR, pass: PassKind::Parse, message: "Repair: delete '{$deleted->lexeme}'", span: $deleted->span);

                return new ErrorNode(nodeSpan: $deleted->span, message: 'Repaired (delete)', code: DiagnosticCode::CPCT_REPAIR, expected: $expected);
            }

            if ($this->probeInsert($cursor)) {
                $bag->hint(code: DiagnosticCode::CPCT_REPAIR, pass: PassKind::Parse, message: "Repair: insert {$expected[0]->name} before '{$token->lexeme}'", span: $token->span);

                return new ErrorNode(nodeSpan: $token->span, message: 'Repaired (insert)', code: DiagnosticCode::CPCT_REPAIR, expected: $expected);
            }
        }

        $sync = SynchronizationSet::statement();

        while (!$cursor->isAtEnd() && !isset($sync[$cursor->current()->kind->name])) {
            $cursor->consume();
        }

        $cursor->match(TokenKind::Semicolon);

        return new ErrorNode(nodeSpan: $token->span, message: 'Unrecoverable', code: $code, expected: $expected);
    }

    /**
     * Gives up on input nested deeper than MAX_DEPTH: one error, the rest
     * of the source skipped, and every report of the levels above demoted
     * to the cascade.
     */
    public static function abandon(TokenCursor $cursor): ErrorNode
    {
        $token = $cursor->current();
        $bag   = $cursor->bag();

        $bag?->error(
            code: DiagnosticCode::NESTING_TOO_DEEP,
            pass: PassKind::Parse,
            message: 'Nesting deeper than ' . self::MAX_DEPTH . ' levels; the rest of the source is skipped',
            span: $token->span,
        );

        while (!$cursor->isAtEnd()) {
            $cursor->consume();
        }

        $bag?->suppressCascade(PHP_INT_MAX, DiagnosticCode::NESTING_TOO_DEEP);

        return new ErrorNode(nodeSpan: $token->span, message: 'Nesting too deep', code: DiagnosticCode::NESTING_TOO_DEEP);
    }

    public function remainingBudget(): int
    {
        return $this->budget;
    }

    /** @param list<TokenKind> $expected */
    private function probeDelete(TokenCursor $cursor, array $expected): bool
    {
        if (!\in_array(needle: $cursor->peek(1)->kind, haystack: $expected, strict: true)) {
            return false;
        }

        return $this->shiftsCleanly($cursor, 2);
    }

    private function probeInsert(TokenCursor $cursor): bool
    {
        $current = $cursor->current();

        if ($current->span->start->line <= $cursor->previous()->span->end->line) {
            return false;
        }

        if (!$this->grammar->isStatementLeader($current->kind) && !$this->grammar->isExpressionLeader($current->kind)) {
            return false;
        }

        return $this->shiftsCleanly($cursor, 0);
    }

    private function shiftsCleanly(TokenCursor $cursor, int $from): bool
    {
        for ($i = $from; $i < $from + self::N_SHIFTS; ++$i) {
            $kind = $cursor->peek($i)->kind;

            if ($kind === TokenKind::Error) {
                return false;
            }

            if ($kind === TokenKind::Eof) {
                return true;
            }
        }

        return true;
    }
}
