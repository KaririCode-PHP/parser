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

final class ErrorRecovery
{
    private const int N_SHIFTS       = 3;
    private const int CASCADE_WINDOW = 10;

    private int $budget;

    private readonly PhpGrammar $grammar;

    public function __construct(int $budget = 50)
    {
        $this->budget  = $budget;
        $this->grammar = new PhpGrammar();
    }

    public function recover(TokenCursor $cursor, DiagnosticBag $bag, int $code, TokenKind ...$expected): ErrorNode
    {
        $expected = array_values($expected);

        $token = $cursor->current();
        $names = implode('|', array_map(static fn (TokenKind $k): string => $k->name, $expected));

        $bag->error(
            $code,
            PassKind::Parse,
            "Expected {$names}, got '{$token->lexeme}' at {$token->span->start->line}:{$token->span->start->column}",
            $token->span,
        );
        $bag->suppressCascade(self::CASCADE_WINDOW, $code);

        if ($this->budget > 0 && $expected !== []) {
            --$this->budget;

            if ($this->probeDelete($cursor, $expected)) {
                $deleted = $cursor->consume();
                $bag->hint(DiagnosticCode::CPCT_REPAIR, PassKind::Parse, "Repair: delete '{$deleted->lexeme}'", $deleted->span);

                return new ErrorNode($deleted->span, 'Repaired (delete)', DiagnosticCode::CPCT_REPAIR, $expected);
            }

            if ($this->probeInsert($cursor)) {
                $bag->hint(DiagnosticCode::CPCT_REPAIR, PassKind::Parse, "Repair: insert {$expected[0]->name} before '{$token->lexeme}'", $token->span);

                return new ErrorNode($token->span, 'Repaired (insert)', DiagnosticCode::CPCT_REPAIR, $expected);
            }
        }

        $sync = SynchronizationSet::statement();

        while (!$cursor->isAtEnd() && !isset($sync[$cursor->current()->kind->name])) {
            $cursor->consume();
        }

        $cursor->match(TokenKind::Semicolon);

        return new ErrorNode($token->span, 'Unrecoverable', $code, $expected);
    }

    public function remainingBudget(): int
    {
        return $this->budget;
    }

    /** @param list<TokenKind> $expected */
    private function probeDelete(TokenCursor $cursor, array $expected): bool
    {
        if (!\in_array($cursor->peek(1)->kind, $expected, true)) {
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
