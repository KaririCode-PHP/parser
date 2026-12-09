# Chapter 6 — Investigating the Tracing JIT Paradox (`ADR-022`, `PR #197` & `§5.30`)

> **Core thesis:** Under Zend Tracing JIT, trace-specific optimizations can improve selected workloads, but compatibility and paired evidence govern acceptance.

---

## 6.1 Diagnosing the Gap With `opcache.jit_debug` & Tracing JIT Cachegrind

After `PR #195`, KaririCode already executed **31.6% fewer OPcache instructions** than `nikic/php-parser` and won **18/18 non-JIT scenarios**, yet trailed in 5 of 9 Tracing JIT scenarios (`8.4` and `8.5`).

Side-by-side Tracing JIT Cachegrind (`8.4.28 nikic`) plus `opcache.jit_debug=0x3b000` suggested the following candidate causes in the supplied historical investigation:

1. **Trace terminators inside hot loops (`ADR-022`, `PR #197`):**
   - `try / finally` (`ZEND_FAST_CALL`) in `ExpressionParser::parse()` and `parseArrayItems()` interrupted trace stitching on every expression frame (`try / catch` + normal restore eliminated `FAST_CALL` completely).
   - Property hooks (`Span::$start` / `$end`) read inside loops emitted `8` trace aborts (`8 → 0` when hoisted).
2. **`ZEND_COALESCE` (`??`), `?->`, and `min()` / `max()` on hot paths (`PR #197`):**
   - Replacing hot `??` with `isset() ? :` and `min()`/`max()` with inline ternaries cut `coalesce_fallback` by **−74.4%** (`2.23 M → 0.57 M Ir`).
   - Reproduce with [`examples/10-coalesce-vs-isset-jit.php`](../examples/10-coalesce-vs-isset-jit.php) and [`examples/11-finally-and-hooks-in-loops.php`](../examples/11-finally-and-hooks-in-loops.php).
3. **Union-type boundaries (`Span|int`) & enum constant fetches (`PR #197`):**
   - Narrowing infix helpers to concrete `Span` and fusing `TokenCursor::joinPrevious()` / `joinExpect()` cut `−2.46 M` OPcache `Ir` and reduced `side_exit_exhausted` from `346 → 303`.
   - Hoisting enum constants and constant arrays cut `class_constants_enums` by **−29.3%**.
4. **Megamorphic virtual calls `$right->span()` across 90+ AST classes (`SPEC-004 §5.30`, Path B3):**
   - Forensic parsing of `opcache.jit_debug=0x3b000` revealed `182` runtime side exits concentrated at `$right === $this->group ? $right->extent() : $right->span()` (`parseBinary:1586` 54 exits, `parseAssignment:1664` 40 exits, `parseShortCircuit:1599` 32 exits, `Span::merge` 24, `Span::__construct` 32) ; polymorphic-call specialization is one hypothesis, not proof of a universal third-class exit rule [R5].

---

## 6.2 Path B3: A Rejected Compatibility Experiment

The candidate added `DiagnosticBag::$clean`, `TokenCursor::spanAfter()` and `joinAfter()` to derive parent spans from cursor offsets. It reported tracing Ir 367.95 M → 364.15 M (−1.03%), trace runtime 5.18 M → 4.31 M, and logged side exits 2,740 → 2,598. Its supplied paired timing ratios were mixed and changes relative to production were below the prior 3% practical margin. The reported 71/71 changed-line mutant kills were supplied without raw artifacts. None of these is an independently verified production improvement [E3].

```mermaid
flowchart TD
    A[Interpolated RHS] --> B[Materialized Position endpoints]
    B --> C[Baseline Span merge reuses endpoints]
    B --> D[Candidate derives offsets and new endpoints]
    C --> E[Shared identity preserved]
    D --> F[Equal offsets but different reference graph]
    F --> G[Independent CI failure and rejection]
```

`StringInterpolation::fragmentTokens()` can materialize both endpoints even with a clean diagnostic bag. The general `Span::merge()` path reuses selected existing `Position` objects. B3's offset-only derivation lost that identity and changed serialization topology. Independent CI failed on PHP 8.4 and 8.5; PR #199 restored the production blobs and retained regression tests for interpolation identity, serialization and streamed parenthesized operands. The corrected CI passed, with no fresh mutation or benchmark claim [E3]. The toy example 12 demonstrates offset equality **and** identity inequality; it is not a replacement for integrated regression tests.

## 6.3 Observed Performance Trade-offs and Engineering Stopping Criteria

The official production reference is 4775254 (Chapter 7). Its PHP 8.4 JIT ratios against nikic are 1.073, 1.103 and 1.046 (own, nikic, Symfony). Native typing, allocation and guard costs remain hypotheses to investigate rather than proven structural lower bounds. PHP 8.6's nine lowest observed times are workload-specific, not a universal win or a proof of backend causality.

A Pareto frontier would require defined objectives and a demonstrated nondominated set in a specified search space. This finite campaign establishes neither a global frontier nor impossibility of further improvements. Stop when a candidate fails contracts or its verified benefit does not justify complexity; reconsider only with representation-preserving design, unchanged gates, and new paired evidence. See [References R5–R7, E1–E3](../REFERENCES.md).
