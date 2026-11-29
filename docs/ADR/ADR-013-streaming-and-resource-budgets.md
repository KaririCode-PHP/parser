# ADR-013: Streaming Cursor and Cooperative Resource Budgets

## Status

Accepted — merged through PRs #7, #8, #9 and #10.

## Date

2026-11-29

## Context

Full token retention increased the memory cost of large inputs. A bounded
recovery budget alone did not bound lexical work, AST construction or the
duration of a parse. The IDE and service hosts need explicit cancellation
and resource policies without changing default parsing behaviour or
requiring new runtime dependencies.

### Prior Art

- ADR-005 (generator-backed lexer) and ADR-008 (cursor and incremental structures).
- ADR-010 (Devkit quality gates) and ADR-012 (nesting recovery).
- PHP monotonic time (`hrtime`), weak object keys (`WeakMap`) and
  generator suspension.

## Decision

1. The internal parser cursor uses a forward-only token window. It retains
   the previous token, demanded lookahead and the interval pinned by active
   marks. Marks are restored or committed in LIFO order; invalid restore or
   commit in window mode raises a logic error. Public lexer streams and
   cursors created from token lists retain history by default.
2. `ParseConfig::$limits` is nullable and opt-in. A fresh `ResourceBudget`
   accounts for raw source bytes, shared lexer tokens (excluding EOF,
   including interpolation), observed AST nodes, subtree depth and shared
   statement/expression recursion. Weak keys avoid keeping discarded nodes
   alive. Depth is checked before further descent and when computing the
   observed subtree depth. Limited parses bypass AST memoisation.
3. Optional elapsed-time and cancellation checks are cooperative. They run
   at entry, token and AST checkpoints, inside long outer-lexer loops,
   during interpolation scans, and at semantic traversal boundaries.
   The native binder and type checker check each visited node.
4. `BudgetAwareBinder` and `BudgetAwareTypeChecker` extend their original
   contracts with an optional budget parameter. The parser negotiates these
   capabilities without requiring existing external passes to change.
5. Exhaustion records terminal diagnostic 9626 and aborts the pipeline
   internally. `PhpParser::parse()` returns a null AST, not a partially
   accepted tree. Recursive calls on the same active parser instance are
   rejected with `LogicException`; sequential reuse remains supported.
6. Lex timing accumulates actual outer generator execution; Parse timing
   excludes that duration. Nested interpolation work belongs to Parse.
   Aborted parses do not promise complete pass timings.
7. Quality evidence includes seeded structural differential tests,
   malformed-input determinism, isolated watchdog fuzzing and a
   fresh-process memory benchmark for history, window and full parsing.
   See SPEC-003, SPEC-004 and QD-V433 for evidence and limitations.

## Consequences

### Positive

- Ordinary forward parsing no longer retains its entire token history.
- Hosts can reject oversized input and cancel native semantic traversal.
- Legacy cursor modes and semantic interfaces remain compatible.
- Resource exhaustion and benchmark regressions have reproducible tests.

### Negative

- Source, AST and some temporary structures still scale with input size.
  Large lookahead and long-lived marks can retain many tokens.
- Native string/regex operations, individual rule evaluations and
  non-budget-aware external passes are not preemptible. Limits are not
  hard time, heap or RSS guarantees.
- Cooperative checks and per-token timing have a runtime cost; benchmark
  throughput and peak memory must be measured rather than inferred.
- For untrusted workloads, hosts still need independent process isolation,
  external time/memory limits and controlled concurrency.

## Alternatives Considered

| Alternative | Reason not selected |
|---|---|
| Make the public cursor forward-only by default | Breaks existing lookbehind and restore users |
| Put hard process limits inside the library | A library cannot safely own a host process or its global resource policy |
| Require budget parameters in the original semantic interfaces | Breaks third-party implementations |
| Reuse cached ASTs during limited parses | Can bypass lexical and construction accounting |
| Treat a PHP heap measurement as process memory | Heap usage excludes other process allocations |

## References

- [PR #7](https://github.com/KaririCode-PHP/parser/pull/7),
  [PR #8](https://github.com/KaririCode-PHP/parser/pull/8),
  [PR #9](https://github.com/KaririCode-PHP/parser/pull/9),
  [PR #10](https://github.com/KaririCode-PHP/parser/pull/10).
- SPEC-001 (diagnostic 9626), SPEC-003 (P2, P3, P4 and P5),
  SPEC-004 (performance evidence), SECURITY.md.
- PHP manual: [hrtime](https://www.php.net/manual/en/function.hrtime.php),
  [WeakMap](https://www.php.net/manual/en/class.weakmap.php),
  [getrusage](https://www.php.net/manual/en/function.getrusage.php).
