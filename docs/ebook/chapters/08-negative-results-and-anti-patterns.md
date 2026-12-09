# Chapter 8 — Negative Results & Anti-Patterns (`ANTI-01` – `ANTI-15`)

> **Core thesis:** Documenting what *failed* — with exact measurements and Zend VM explanations — saves future engineers more time than documenting what succeeded.

The following historical candidates were reported as rejected or prohibited. Evidence strength varies; Path B summaries lack raw samples and profiles (`SPEC-004 §5.13–§5.30`).

---

## 8.1 Complete Catalog of 15 Empirically Rejected Optimizations

| ID | Candidate Idea | Measured Outcome | Reported interpretation or contract |
|---|---|---|---|
| `ANTI-01` | Store `final TokenCursor` in `$this->cursor` instead of passing as a parameter (`E3a`) | OPcache **`+0.71 M Ir`**, PHP 8.5 JIT **`+4.5%` slower** (`1.035 → 1.082`) | `RECV(final T)` is 1 pointer check in JIT and stays in a CV register; `$this->cursor` forces `FETCH_OBJ_R` + refcount churn on every frame. |
| `ANTI-02` | Rewrite `++$this->position` as `$this->position = $this->position + 1` on `public private(set) int` | JIT IR degraded from `CALL/2` to `CALL/4` | `opcache.jit_debug=0x1000000` proved `++$this->position` emitted `zend_jit_inc_typed_prop` IR. |
| `ANTI-03` | Replace `match ($enum->name)` with `match ($enum)` | Worse JIT latency and higher `Ir` | `match ($enum->name)` compiles to $O(1)$ C hash jump table (`ZEND_MATCH`); enum identity compiles to $O(K)$ linear chain. |
| `ANTI-04` | Skip malformed-interpolation fragment lexing unconditionally (`cannotCloseBraced()`) | **`21/23` plain diffs, `21/23` budget diffs** (`54 → 6` charged tokens) | Silently dropped lexical diagnostics (`9501/9503/9504`) and altered `ResourceBudget` abort points. Only valid when provably unbudgeted and diagnostic-equivalent (`§5.25`). |
| `ANTI-05` | Pool `Position` endpoints or partially materialize one `Span` endpoint | Broke native `==` equality & `serialize()` wire format | Native `==` compares internal private slots directly; pooling emits `serialize()` object backreferences (`r:`). |
| `ANTI-06` | Methods-only persistent inheritance overlay | Memory `42 → 18 MiB`, but type-checking slowed **`138 → 188 ms` (+36%)** | Repeated effective-view reconstruction cost far exceeded memory savings. Narrower empty-child CoW sharing (`§5.26`) won cleanly. |
| `ANTI-07` | Unconditional coordinate cache in `StringInterpolation` | Slowed dense and randomized interpolation inputs | Cache upkeep exceeded hit rate on non-repeating offsets; direct `translateFrom()` (`§5.20`) improved the tested cases. |
| `ANTI-08` | Raise `opcache.jit_max_exit_counters` (8×) or warm-up rounds to "fix" PHP 8.4 JIT | Eliminated 261 exit aborts, yet median rose `58.54 → 62.49 ms` | Deployment INI tuning is not a library fix and cannot cure polymorphic helper IPC costs. |
| `ANTI-09` | Drop native PHP types or `readonly` to avoid `zend_check_user_type_slow` | **Forbidden (`ADR-022` / ARFA 1.3)** | Violates static safety, immutability, and public contracts; later tested builds show a smaller observed gap. |
| `ANTI-10` | Rebuild `\PhpToken` wrappers around `token_get_all()` or call `ReflectionClass::newInstanceWithoutConstructor()` per instance | Slower than `PhpToken::tokenize()` and slower than cloning a single template | Call Reflection **once** on `Span::blank()`, then `clone $blank`. |
| `ANTI-11` | Replace recursive Pratt descent with an iterative 7-array SoA stack (`Path B1`) | OPcache **`+2.2% Ir`**, aborts `+137`, JIT **`+4–11%` slower**, nesting `6 > 3` | Initializing 7 arrays penalizes ~75% leaf calls; HashTable allocation exceeds 1 PHP call frame. |
| `ANTI-12` | Inline multi-branch fast paths (`Arrow` + leaf-RHS binary) inside saturated `ExpressionParser::parse()` (`Path B2a`) | OPcache `0.6741 → 0.6745`, aborts **`+115`**, exit exhaustions **`+16`** | `parse()` already compiles 49 traces before the `8,192` cap exhausts at T385; new branches multiply side-exit sites. |
| `ANTI-13` | Duplicate loop exit guard ("leaf early-return peeling") before `while (true)` in `parse()` (`Path B4`) | Aborts **`+165`**, logged exits **`+308`**, p50 **`116.59 → 124.52 ms`** | Doubling the `$power <= $minBp` exit guard inside a saturated trace root accelerates exit-counter exhaustion. |
| `ANTI-14` | Hoist `readonly Span` to abstract `Node` via `parent::__construct()` or write typed `?Span $this->lastSpan` on every leaf (`Path B3 Probe`) | `parent::__construct()` **`+5.6%` slower**; typed `$this->lastSpan` **`+3.6–5.0%` slower** | Adds a PHP constructor call to 100% of allocations or `zend_jit_assign_to_typed_prop` to every leaf, even when unread. |
| `ANTI-15` | Accept a JIT refactor from OPcache-only `Ir` or single `min_ms` without Tracing JIT Cachegrind (`Path B5b`) | OPcache improved `0.6735 → 0.6733`, single `min_ms` `111.11 ms`, **but Tracing JIT Cachegrind regressed `+3.06 M Ir` (`364.15 → 367.21 M`)** | Subtle control-flow shifts compiled **11 fewer root traces** (`421 → 410`) in PHP 8.4 JIT. Inspect both modes; confirm correctness and latency. |

---

## 8.2 Decision Tree for Evaluating Any New JIT Hypothesis

```mermaid
flowchart TD
    H["New PHP Performance Hypothesis"] --> M1{"Does it weaken types, readonly, diagnostics, budgets, ==, or serialize()?"}
    M1 -->|Yes| STOP1["REJECT IMMEDIATELY (ANTI-04, ANTI-05, ANTI-09)"]
    M1 -->|No| M2{"Does it add branches inside a saturated JIT root (jit_debug)? "}
    M2 -->|Yes| WARN["HIGH RISK (ANTI-11..13) — Prefer monomorphic helper outside root"]
    M2 -->|No| TEST["Implement minimal isolated candidate"]
    WARN --> TEST
    TEST --> G1["1. PHPUnit (8.4/8.5/8.6) + Differential + Complexity + ARFA"]
    G1 --> G2["2. OPcache Cachegrind AND Tracing JIT Cachegrind (ANTI-15!)"]
    G2 -->|"Unexplained regression"| REJ["INVESTIGATE & DOCUMENT"]
    G2 -->|"Evidence supports further testing"| G3["3. Paired Rotated CPU-Pinned Bench (95% CI) + Infection >= 95% MSI"]
    G3 --> ACC["ACCEPT & RECORD IN SPEC-004"]
```

## 8.3 Compatibility rejection: Path B3

The candidate was rejected independently, not accepted as an optimization. Equal offset values did not preserve the endpoint identity graph or serialized references; CI reproduced this on real interpolation ASTs. Retain the regression rather than weaken the contract. See Chapter 6 and [E3](../REFERENCES.md).
