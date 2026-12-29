<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Diagnostic;

use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\ValueObject\Diagnostic;
use KaririCode\Parser\ValueObject\Span;

// ── Diagnostic Bag — O(1) Bucket Architecture ────────────────────────
//
// ADR-007. Accumulates diagnostics across all five ARFA 1.3 passes.
// Two secondary indexes ($byPass, $errorItems) enable O(1) queries
// for forPass() and errors() — eliminating O(n) array_filter()
// calls on every invocation.

/**
 * Collects the diagnostics of every pass with O(1) queries by pass and for
 * errors, demotes errors to info inside a cascade window after a primary
 * error, and stops recording errors past its limit.
 *
 * Preconditions: codes lie in 9500–9999 (asserted); suppressCascade() is
 * called right after the primary error.
 *
 * Thread-safety: one bag per parse; it mutates as passes report.
 *
 * Side effects: none beyond its own state.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
 * use KaririCode\Parser\Enum\PassKind;
 * use KaririCode\Parser\Enum\Severity;
 * use KaririCode\Parser\ValueObject\Span;
 *
 * $bag = new DiagnosticBag(max: 50);
 * $bag->warning(DiagnosticCode::UNUSED_IMPORT, PassKind::Bind, 'Unused import', Span::zero());
 * $bag->error(DiagnosticCode::UNEXPECTED_TOKEN, PassKind::Parse, 'Unexpected token', Span::zero());
 *
 * assert($bag->count() === 2 && $bag->errorCount() === 1);
 * assert($bag->forPass(PassKind::Bind)[0]->severity === Severity::Warning);
 * ```
 *
 * References: ADR-002 §5, ADR-007; SPEC-001. ARFA 1.3 P5: observable
 * diagnostics.
 *
 * @api
 */
final class DiagnosticBag
{
    /** @var list<Diagnostic> */
    private array $items = [];

    /** @var array<string, list<Diagnostic>> */
    private array $byPass = [];

    /** @var list<Diagnostic> */
    private array $errorItems = [];

    private int $errorCount = 0;

    private bool $truncated = false;

    /** Consumed tokens left in the cascade window (ADR-002 §5); read by TokenCursor. */
    public private(set) int $cascadeRemaining = 0;

    private ?int $cascadeSourceCode = null;

    public function __construct(
        private readonly int $max = 200,
        private readonly int $maxNonErrors = 800,
    ) {}

    // ── Mutation ─────────────────────────────────────────────────────────

    public function add(Diagnostic $diagnostic): void
    {
        // A precondition checked in development; it narrows no type (E-077).
        \assert(
            $diagnostic->code >= 9500 && $diagnostic->code <= 9999,
            "Diagnostic code {$diagnostic->code} is outside the Parser range 9500–9999",
        );

        $effective = $diagnostic;

        // ADR-002 §5: cascade suppression window
        if ($this->cascadeRemaining > 0 && $effective->severity === Severity::Error) {
            $effective = new Diagnostic(
                code: DiagnosticCode::CASCADE_SUPPRESSED,
                severity: Severity::Info,
                pass: $effective->pass,
                message: "(cascade) {$effective->message}",
                span: $effective->span,
                cascadeOf: $this->cascadeSourceCode,
            );
        }

        // Reserve capacity for primary errors even when hints fill their own budget.
        $limitReached = $effective->severity === Severity::Error
            ? $this->errorCount >= $this->max
            : \count($this->items) - $this->errorCount >= $this->maxNonErrors;

        if ($limitReached) {
            $this->truncated = true;

            return;
        }

        $this->items[] = $effective;
        $this->byPass[$effective->pass->name][] = $effective;

        if ($effective->severity === Severity::Error) {
            ++$this->errorCount;
            $this->errorItems[] = $effective;
        }
    }

    /**
     * Adds $diagnostic ahead of the first diagnostic that starts after byte
     * $offset, where a pass that reports in source order would have put
     * it: a check that runs after the walk reports what Zend reports as it
     * reaches that offset. At the end when none starts after it; the
     * cascade window and the limits of add() apply.
     *
     * @internal for the semantic passes (CompileTimeLinker)
     */
    public function insert(Diagnostic $diagnostic, int $offset): void
    {
        $index = null;

        foreach ($this->items as $i => $item) {
            if ($item->span->startOffset > $offset) {
                $index = $i;

                break;
            }
        }

        $count = \count($this->items);
        $this->add($diagnostic);

        if ($index === null || \count($this->items) === $count) {
            return;
        }

        $added = \array_pop($this->items);
        \assert($added !== null); // add() has just appended to the list, and array_pop() is typed for any list (E-077).
        \array_splice(array: $this->items, offset: $index, length: 0, replacement: [$added]);
        $this->byPass     = [];
        $this->errorItems = [];

        foreach ($this->items as $item) {
            $this->byPass[$item->pass->name][] = $item;

            if ($item->severity === Severity::Error) {
                $this->errorItems[] = $item;
            }
        }
    }

    /** The terminal resource failure has a reserved slot outside normal limits. */
    public function resourceLimit(string $message, Span $span): void
    {
        $diagnostic = new Diagnostic(code: DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, severity: Severity::Error, pass: PassKind::Parse, message: $message, span: $span);
        $this->items[] = $diagnostic;
        $this->byPass[PassKind::Parse->name][] = $diagnostic;
        $this->errorItems[] = $diagnostic;
        ++$this->errorCount;
    }

    // ── Cascade suppression (ADR-002 §5) ─────────────────────────────────

    /**
     * Opens (or extends) a window of $tokenWindow consumed tokens during
     * which new errors are demoted to Info 9603. Call it right AFTER the
     * primary error; TokenCursor::consume() ticks the window.
     */
    public function suppressCascade(int $tokenWindow, int $primaryCode): void
    {
        $this->cascadeRemaining = $tokenWindow;
        $this->cascadeSourceCode = $primaryCode;
    }

    public function clearCascade(): void
    {
        $this->cascadeRemaining = 0;
        $this->cascadeSourceCode = null;
    }

    public function isTruncated(): bool
    {
        return $this->truncated;
    }

    public function tickCascade(): void
    {
        if ($this->cascadeRemaining > 0) {
            --$this->cascadeRemaining;
        }
    }

    // ── Convenience factories ────────────────────────────────────────────

    public function error(int $code, PassKind $pass, string $message, Span $span): void
    {
        $this->add(new Diagnostic(code: $code, severity: Severity::Error, pass: $pass, message: $message, span: $span));
    }

    public function warning(int $code, PassKind $pass, string $message, Span $span): void
    {
        $this->add(new Diagnostic(code: $code, severity: Severity::Warning, pass: $pass, message: $message, span: $span));
    }

    public function info(int $code, PassKind $pass, string $message, Span $span): void
    {
        $this->add(new Diagnostic(code: $code, severity: Severity::Info, pass: $pass, message: $message, span: $span));
    }

    public function hint(int $code, PassKind $pass, string $message, Span $span): void
    {
        $this->add(new Diagnostic(code: $code, severity: Severity::Hint, pass: $pass, message: $message, span: $span));
    }

    // ── Queries — O(1) (GAP-12) ──────────────────────────────────────────

    /** @return list<Diagnostic> */
    public function forPass(PassKind $pass): array
    {
        return $this->byPass[$pass->name] ?? [];
    }

    /** @return list<Diagnostic> */
    public function errors(): array
    {
        return $this->errorItems;
    }

    /** @return list<Diagnostic> */
    public function all(): array
    {
        return $this->items;
    }

    public function errorCount(): int
    {
        return $this->errorCount;
    }

    public function count(): int
    {
        return \count($this->items);
    }

    public function isEmpty(): bool
    {
        return $this->items === [] && !$this->truncated;
    }
}
