# ADR-002: CPCT+-Inspired Error Recovery

## Status

Accepted

Amended by ADR-012 (4.1.0): `ErrorRecovery::recover()` takes the expected kinds as a list; the probes rewind `TokenCursor`, and `TokenBuffer`, which nothing used, is removed.

## Date

2026-03-07

**Spec:** V4.0  
**Supersedes:** —  
**Related:** ADR-001 (Pratt engine), SPEC-001 §2 (error codes 9600–9602)

## Context

A parser that aborts on the first syntax error is not viable for the primary
consumption contexts of `KaririCode\Parser`:

- **LSP language server:** Files are perpetually in a partially-valid state
  during editing. A single missing semicolon must not suppress all
  diagnostics for the remainder of the 1 000-line file.
- **PHPStan / Psalm plugin:** Static analysis must proceed even on files
  with minor syntax issues; a fully-null AST forces the analyser to report
  no findings — worse than a partial analysis.
- **CI linting pipeline:** Multiple errors per file are expected during
  refactoring; the developer needs all of them at once, not one per run.

The key challenge is **cascade errors**: after the first genuine error,
the parser state is incorrect. Parsing additional tokens in the wrong state
produces dozens of secondary "errors" that are not real — they are symptoms
of the primary error. Cascade errors are more disorienting than the primary
error itself; suppressing them is as important as detecting the original
fault.

### §2 Taxonomy of PHP syntax errors

The categories below are the ones this recovery is designed for. **No
frequencies are claimed.** An earlier revision quoted percentages "from the
top 500 Packagist packages"; published packages are syntactically valid, so
that corpus cannot yield syntax-error statistics, and the numbers had no
source. The only large-scale measurement this ADR relies on is Diekmann &
Tratt's: 200,000 real-world syntactically invalid **Java** programs (§9).

| Category | Example | Cheapest repair |
|----------|---------|-----------------|
| Missing semicolon | `$x = 1` ⏎ `$y = 2` | insert `;` |
| Extra/wrong closing delimiter | `}` at wrong nesting; `]` for `)` | delete |
| Missing comma in argument list | `f($a $b)` | insert `,` |
| Misspelled keyword | `functoin`, `pubilc` | none (lexes as identifier) |
| Wrong operator | `=>` instead of `==` | replace |
| Structural | missing class body | synchronise (Phase 2) |

The first three are single-token edits — the cheap case Phase 1 targets.

## Decision

Adopt a **three-phase recovery strategy** that borrows one idea from CPCT+
(Diekmann & Tratt, ECOOP 2020). It is **not** the CPCT+ algorithm: CPCT+
searches LR parser configurations for the complete set of minimum-cost
repair sequences; this hand-written recursive-descent/Pratt parser has no LR
automaton to search.

### Phase 1 — Repair probes (single token)

Two probes, tried in order (`Core/Parser/Recovery/ErrorRecovery.php`):

1. **Delete** — accepted when the *next* token is one of the expected kinds
   (the current token is spurious). The token is consumed.
2. **Insert** — accepted when the offending token starts a new line and can
   begin a statement or expression (the classic missing `;`). Nothing is
   consumed; the expected token is treated as virtually present.

A *replace* probe is not implemented. Both probes also require the next
**N_shifts = 3** tokens to be free of lexer `Error` tokens. N_shifts = 3 is
the acceptance criterion of Corchuelo et al.'s algorithm, on which CPCT+
builds (Diekmann & Tratt 2020, §3). Deviation: there the continuation is
checked by real LR shifts; here it is checked lexically via
`TokenCursor::peek()`, which is cheaper and weaker.

The primary error is always reported (the input *is* invalid); a successful
probe adds a hint (9600) describing the repair. Two-edit repairs are not
probed and fall through to Phase 2.

### Phase 2 — Synchronisation

If no repair is found, advance the token stream to the nearest member of the
**synchronisation set** — the set of token kinds that reliably begin a valid
new production in the current context:

| Context | Synchronisation set |
|---------|-------------------|
| Top-level | `<?php`, `class`, `interface`, `trait`, `enum`, `function`, `namespace`, `use`, EOF |
| Statement | `;`, `{`, `}`, `if`, `while`, `for`, `foreach`, `return`, `throw`, `try`, EOF |
| Expression | `;`, `)`, `]`, `}`, `,`, EOF |

Tokens between the error site and the synchronisation point are silently
consumed (not represented in the AST). This is the classic "panic mode"
from Aho et al. *Compilers* §4.4.

### Phase 3 — Abandon

If the token stream is already at a synchronisation set member and Phase 1
found no repair, emit an **`ErrorNode`** carrying:

- The offending token and its `Span`
- The diagnostic (code 9601 for unexpected token, 9602 for unrecoverable
  position)
- A list of expected token kinds at the current parse point (populated by
  the Pratt engine and recursive-descent callers)

The `ErrorNode` is inserted into the AST at the failure point, allowing
consumers to round-trip the source even for invalid inputs (essential for
LSP "format-as-you-type" use cases).

### §5 Cascade suppression

After emitting an `ErrorNode`, the recovery system enters a **cascade
suppression window**. Diagnostics emitted within the next **10 tokens**
following the repair or sync point are demoted from `Error` to `Info`
severity and tagged with `cascadeOf: $primaryDiagnosticCode`. This prevents
the "1 typo = 30 errors" pattern observed with panic-mode-only recovery.

The 10-token window is empirically derived: after a single missing `;`,
the parser typically reaches a valid statement boundary within 3–7 tokens.
Setting the window to 10 provides a comfortable margin without suppressing
genuine secondary errors that are > 10 tokens away.

### §6 Budget

`ErrorRecovery` maintains a **repair budget** (default: 50). Each Phase 1
probe attempt consumes one budget unit. When the budget reaches zero:

- No further repair probes are attempted (Phases 1 is skipped).
- Phase 2 (sync) continues to function.
- The parser will eventually reach EOF and terminate.

This prevents infinite loops on pathological inputs (e.g., a file of 10 000
syntactically invalid tokens). Budget is per-`ParseContext` (per-file, per-parse
invocation) and reset at the start of each `PhpParser::parse()` call.

### §8 Interaction with `DiagnosticBag`

Cascade suppression is implemented via a `passThrough: bool` flag on
`DiagnosticBag::add()`. The recovery coordinator sets `$bag->suppressCascade(10)`
after emitting a primary `ErrorNode`; the bag automatically demotes the
next 10 error-severity adds to info-severity with cascade attribution.

See ADR-007 for the O(1) bucket architecture that makes per-pass and
per-severity queries efficient post-recovery.

## Consequences

### Positive

- **Cascade containment**: after a primary error, a window of 10 consumed
  tokens (ticked by `TokenCursor::consume()`) demotes further errors to
  Info 9603. Measured below.

- **Repair hints** give developers actionable, specific feedback rather than
  raw "unexpected token" messages.
- **`ErrorNode` round-tripping** enables LSP formatters and rename operations
  to proceed on files with errors.
- **Bounded complexity** — budget prevents worst-case O(n × token_kinds)
  probe loops.

### Measured (4.1.0) — `php tools/quality/recovery.php 600 <seed>`

Method: one seeded single-token edit (delete / insert / replace) per file of
the 2,593-file corpus, kept only if nikic/php-parser rejects the mutant; 600
mutants per seed. *Error lines* = distinct lines carrying an Error
diagnostic. nikic's `Collecting` error handler is the external reference.

| Seed | Role | Detected | Error lines/file | Exactly one | First error ±1 line | Declarations kept | nikic lines/file · exactly one |
|---|---|---|---|---|---|---|---|
| 20260929 | development | 100 % | 1.82 | 80.2 % | 97.2 % | 93.6 % | 1.53 · 76.3 % |
| 7 | development | 100 % | 1.64 | 80.3 % | 95.2 % | 92.6 % | 1.59 · 73.8 % |
| 1337 | development | 100 % | 1.61 | 79.5 % | 94.7 % | 92.8 % | 1.65 · 73.7 % |
| 42 | development | 100 % | 1.57 | 78.8 % | 94.7 % | 92.8 % | 1.56 · 76.3 % |
| 2718 | holdout | 99.8 % | 1.52 | 83.7 % | 94.2 % | 93.5 % | 1.54 · 77.2 % |
| 31415 | holdout | 99.8 % | 1.73 | 78.2 % | 94.5 % | 92.4 % | 1.69 · 72.0 % |

0 crashes and 0 timeouts (5 s per file). In 4.0.1, 5.3 % of the seed-20260929
mutants produced no error at all. The undetected mutants of every
*development* seed were inspected and drove fixes (seeds 7, 1337 and 42 each
exposed cases the earlier seeds had not), so those rows are fitted. Seeds
2718 and 31415 were run once, after the last fix, and their misses were
deliberately not inspected: **99.8 % (1,198 / 1,200) is the generalisation
estimate**, not 100 %.

The Phase-1 probes contribute little: against panic mode alone
(`errorBudget: 0`) they add 0.4–1.5 pp of declaration retention and
0.2–1.1 pp of "exactly one error". This parser reports slightly more error
lines per file than nikic on four of six seeds (by 0.01–0.29), while more of
its files end with exactly one error on all six.

### Neutral

- Files with many genuine unrepaired errors still produce `ErrorNode`s that
  downstream consumers must handle. The `DiagnosticBag` error count remains
  meaningful because cascade-suppression correctly demotes secondary errors.

### Negative / Trade-offs

- Phase 1 probes only read ahead with `TokenCursor::peek()`: no speculative
  consumption and no rollback. Cost per probe is bounded by N_shifts = 3
  tokens, and the number of probes by the error budget.
- Repair suggestions may be incorrect in rare cases (the parser accepts a
  repair that is syntactically valid but semantically wrong). These are emitted
  as **hints**, not errors, so they do not affect analysis results.

## Alternatives Considered

| Strategy | Description | Tradeoff |
|----------|-------------|----------|
| **Abort on first error** | Return `null` / throw immediately | Simplest; useless for IDE/linter use cases |
| **Panic mode (sync-only)** | Advance tokens until a synchronisation set member is found | Reliable; high cascade-error rate because no attempt to repair; coarse-grained skipping loses AST fidelity |
| **Phrase-level recovery** | Insert/delete/replace around the error site using grammar knowledge | Can recover very precisely; requires encoding repair rules for every grammar production; maintenance burden high |
| **CPCT+-inspired heuristic (chosen)** | Cheap single-token repair probes → panic-mode sync → ErrorNode; budget-bounded | Keeps the AST and a precise hint for the common single-token cases; weaker than CPCT+ (no LR configuration search, no complete repair set) |
| **GLR / Earley with error tokens** | Speculative parallel parse with error tokens | Maximum recovery quality (used in GCC, tree-sitter); O(n³) worst-case; significant complexity overhead not justified for an unambiguous grammar |

## References

- Diekmann, Lukas & Tratt, Laurence — "Don't Panic! Better, Fewer, Syntax
  Errors for LR Parsers", ECOOP 2020, LIPIcs vol. 166, pp. 6:1–6:32,
  doi:10.4230/LIPIcs.ECOOP.2020.6 (arXiv:1804.07133)
- Corchuelo, R., Pérez, J. A., Ruiz, A., Toro, M. — "Repairing Syntax Errors
  in LR Parsers", ACM TOPLAS 24(6), 2002 — origin of N_shifts = 3
- Aho, Lam, Sethi, Ullman — *Compilers: Principles, Techniques, and Tools*
  §4.4 "Error Recovery" (2nd ed., Addison-Wesley, 2006)
- Redziejowski, Roman — "Parsing Expression Grammar as a Primitive Recursive-Descent
  Parser with Backtracking" §3 (2007) — comparison of recovery strategies
- `src/Core/Parser/Recovery/ErrorRecovery.php`
- `src/Core/Parser/Recovery/SynchronizationSet.php`
- `src/Core/Token/TokenCursor.php` (`mark()` / `restore()` for probe rollback)
- ADR-012 — corrections before the first release
- ADR-007 — DiagnosticBag cascade suppression integration
- SPEC-001 §2 — error codes 9600, 9601, 9602
