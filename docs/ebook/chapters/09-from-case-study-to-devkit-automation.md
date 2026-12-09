# Chapter 9 — From Case Study to Proposed Automated Tooling (`kariricode/devkit`)

> **Core thesis:** The case study motivates static advisories and measured refactoring workflows. The following taxonomy is a proposal, not a description of shipped DevKit commands.

---

## 9.1 Closing the Loop: `kariricode/parser` Powers `kariricode/devkit`

Because `kariricode/parser` exposes exact byte `Span`s, `NameBinder`, `PhpTypeChecker`, `ClassTable`, and `ControlFlowBuilder`, a future DevKit analyzer could use these facts to investigate candidate invariants:

- Check object type, aliasing, references and access side effects before considering CoW refactoring (`KC-PERF-001` / `PR #195`).
- Use possible receiver classes as a heuristic; measure actual receiver distribution and traces to diagnose polymorphic calls inside loops or hot recursion (`KC-PERF-027` / Path B3).
- Estimate object size only against a pinned allocator/build profile, then measure actual heap usage (`6/8/10/12` properties, `KC-PERF-009`).
- Cross-reference static findings against live `opcache.jit_debug=0x3b000` logs to inform **saturated-root advisories (`ANTI-12`, `ANTI-13`)**.

---

## 9.2 Proposed 7-Command `kcode perf:*` Platform

```mermaid
flowchart LR
    DEV["Developer / CI"] --> A["kcode perf:audit\n(30 KC-PERF Rules + 15 ANTI Guardrails)"]
    DEV --> F["kcode perf:fix\n(Exact-Span Safe Autofixer + Infection Verify)"]
    DEV --> J["kcode perf:jit-inspect\n(opcache.jit_debug=0x3b000 Forensic Diff)"]
    DEV --> C["kcode perf:cachegrind\n(Plain / OPcache / Tracing JIT 16-Bucket Ir)"]
    DEV --> B["kcode perf:bench\n(Isolated CPU-Pinned Rotated 95% CI)"]
    DEV --> M["kcode perf:memory-lifecycle\n(12-Stage Heap/RSS + Zend MM Bin Scanner)"]
    DEV --> P["kcode perf:pareto\n(PHP 8.4/8.5/8.6 Stopping-Rule Advisor)"]
```

| Command | Role in the Engineering Workflow |
|---|---|
| `kcode perf:audit` | Would run 30 modular AST/Type/CFG rules partitioned into `SAFE-AUTOFIX` (8), `GUIDED-REFACTOR` (16), and `HOT-PATH-ADVISORY` (6), outputting CLI, JSON, or SARIF. |
| `kcode perf:fix` | Would apply formatting-preserving byte-`Span` edits for `SAFE-AUTOFIX` rules and optionally executes `--verify` (PHPUnit + changed-line Infection `>= 95%` MSI). |
| `kcode perf:jit-inspect` | Parses `opcache.jit_debug=0x3b000` logs, ranks runtime side-exit `file:line` sites, would investigate where the `8,192` exit-counter pool saturates, and diffs baseline vs candidate logs. |
| `kcode perf:cachegrind` | Automates steady-state `p1 - p0` / `p2 - p1` Valgrind Cachegrind in **both** OPcache and Tracing JIT, breaking down all 16 Zend Engine `Ir` buckets and flagging OPcache-vs-JIT divergence (`ANTI-15`). |
| `kcode perf:bench` | Runs isolated subprocess benchmarks pinned to one CPU (`taskset -c 0`) with contention detection, mandatory `jit.on === true` assertion, acceptance-digest locks, and paired bootstrap 95% CIs. |
| `kcode perf:memory-lifecycle` | Measures all 12 lifecycle stages (parse → retain → traverse → materialize → serialize → deserialize → release → GC) distinguishing live heap, Zend MM slab, and OS RSS. |
| `kcode perf:pareto` | Would evaluate PHP `8.4 / 8.5 / 8.6` telemetry to separate actionable overhead from structural language/ARFA bounds to advise stopping criteria, not prove a Pareto frontier. |

---

## 9.3 The 30-Rule Taxonomy Summary

- **Algorithmic & CoW (`KC-PERF-001` – `008`):** CoW array-object mutation, linear scans in loops, `array_merge` in loops, `array_shift` queues, `O(1)` buckets/LRU, FIFO CFG worklists, early-exit DFS predicates, hot closure elimination.
- **Memory & Zend MM (`KC-PERF-009` – `014`, `029`):** Zend MM bin alignment (`128 B` vs `160 B`), 63-bit bit-packing & lazy materialization, template cloning with pre-initialized typed properties, columnar SoA streams, generator `finally` state release, streaming `hash_init()`, exact-match single-token span reuse.
- **Tracing JIT (`KC-PERF-015` – `022`, `027`, `028`, `030`):** Hot named arguments (ARFA-aware), `try/finally` & property hooks in loops, `??`/`?->`/`min`/`max`, enum hoisting & `match ($enum->name)`, union-type boundary fusion, cold inner-loop outlining, IIFE elimination, `O(1)` short-circuits & `private const array`, rejected accessor derivation (`spanAfter`): advisory only, empty-`foreach` loop guards, monomorphic signature narrowing.
- **Strings & Text (`KC-PERF-023` – `026`):** native `strcspn`/`strpos`/`substr_count`, `!str_contains()` PCRE guards, offset-based line scanning vs `explode("\n")`, `strlen()`/`count()`/`strtolower()` hoisting.

**Status:** all seven commands and all 30 rules are Proposed in this manuscript; no implementation or validation claim is made. A rule may graduate only with an implementation commit, tests and evidence. No automatic replacement of finally, worklist ordering, property hooks or CoW is safe without semantic proof and regressions; FIFO must preserve the fixed point and hoisting requires invariance and no observable side effects. B3 is a negative guardrail, not a safe autofix. See [DevKit repository](https://github.com/KaririCode-PHP/devkit) and [E3, R5, R9–R11](../REFERENCES.md).
