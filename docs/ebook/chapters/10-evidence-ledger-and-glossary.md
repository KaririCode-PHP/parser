# Chapter 10 — Evidence Ledger, Reproducibility & Glossary

---

## 10.1 Canonical Revision & PR Evidence Ledger

| Milestone | PR / Revision | Core Deliverable | Reported metric / evidence status |
|---|---|---|---|
| Editions 0.1–0.2 | PR #141 (`7e1a3de`) | Fundamentals, boundary tests, shard-local MSI lessons | Mutation gate discipline established |
| Edition 0.3 | PR #145 (`ADR-014`, `§5.2`) | Indexed native columnar SoA path | `2.4×` throughput; `828/828` equiv, `22,260` lexer diff |
| Performance Locks | PR #174 (`ADR-021`) | Locked 3-corpus Valgrind Cachegrind gate | `0.6936 nikic`, `0.6919 symfony`, `0.7019 own` |
| Lazy Span Positions | `ADR-020` (`§5.11`) | Lazy `SourceLines`-backed `Span` | Eliminated eager per-token `Position` allocation |
| JIT-Friendly Syntax Pass | PR #181–#184 (`ADR-022`, `§5.13–§5.14`) | Removed `try/finally` (`FAST_CALL`), `??`→`isset`, enum dispatch | Eliminated primary trace terminators |
| Deep Performance Review | PR #189–#190 (`351cb69`, `§5.15–§5.16`) | Native helper attribution, Ubuntu vs Debian crossover, 10-shard full mutation | `19,848` mutants, `94.01%` MSI, `100%` coverage |
| Third-Order Closure | PR #191 (`42193b8`, `§5.17`) | `rekeyed()` `253×`, native scanning `146×`, 63-bit packed `Span` (`−151.5 MiB`), FIFO `10.1×`, DFS `5.4×`, linking `3.39×` | 4 MiB live heap `494.05 → 342.56 MiB` (`−30.7%`) |
| Span Lifecycle & CoW Inheritance | PR #192–#193 (`a0c4bd3`, `0e1428b`, `§5.18–§5.28`) | Direct `mergePacked()`, `translateFrom()`, streaming `hash_init()`, empty-child CoW tables | `17/17` (`100%`) selective MSI in PR #193 |
| Competitive Audit | PR #194 (`20feff6`) | 9-lane audit vs `nikic`, `microsoft`, `phpactor` | Full `docs/benchmarks/competitive-audit/` package |
| CoW Array Separation Fix | PR #195 (`2cc6bcd`) | Fixed quadratic `skip()` `$native[$i]->id` separation | `0.6836 nikic`, `0.6818 symfony`, `0.6879 own` |
| JIT Engineering Closure | PR #197–#198 (`4775254`, `c37bc4e`, `§5.29`) | Fused `joinPrevious`/`joinExpect`, hook/coalesce/const-array cleanup | **23/27** lowest observed minima; final independent selective MSI 97.6253% (E1/E2) |
| Pratt Trace-Continuity (Path B3) | PR #199, PATH-B-REVIEW | Rejected; production restored, regression tests retained | Supplied −3.80M Ir and 71/71 mutant kills unverified; independent compatibility CI failed candidate (E3) |

---

## 10.2 Reproducibility Commands

```bash
# 1. Lint & smoke-test all 16 e-book examples
./docs/ebook/examples/smoke-test.sh php .

# 2. Run any JIT microbenchmark in process-isolated mode on CPU 0
taskset -c 0 php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M \
  docs/ebook/examples/12-megamorphic-dispatch-vs-context.php --isolated

# 3. Official 3-corpus ADR-021 deterministic Cachegrind gate
python3 tools/quality/performance-gate.py measure --php php --out /tmp/ir.json \
  nikic=vendor/nikic/php-parser/lib symfony=build/perf/symfony own=build/perf/own/src
python3 tools/quality/performance-gate.py check --baseline tools/quality/performance-baseline.json /tmp/ir.json

# 4. Full JIT debug forensics + OPcache vs Tracing JIT Cachegrind
./docs/ebook/examples/16-tracing-jit-cachegrind-and-debug.sh . vendor/nikic/php-parser/lib php

# 5. Full quality & mutation gates
composer test && composer phpstan && composer psalm && composer complexity && composer cs-check
```

---

## 10.3 Zend Engine, JIT & Performance Glossary

- **AoS vs SoA (Array of Structures vs Structure of Arrays):** Storing `N` objects each with 4 fields (AoS) allocates `N` Zend objects; storing 4 parallel packed arrays of length `N` (SoA) eliminates per-element object headers and garbage-collection roots.
- **Copy-on-Write (CoW) Separation (`zend_array_dup`):** PHP shares arrays by reference count (`refcount >= 2`). In the studied shared-array write-context path (`ZEND_FETCH_DIM_W`), Zend separated the array before object mutation; behavior depends on sharing and access context.
- **Exit-Counter Exhaustion (`too many side exits`):** Zend Tracing JIT caps process-wide side-exit counters at `opcache.jit_max_exit_counters` (default `8,192`). Once exhausted, further side traces abort and fall back to the interpreter.
- **Ir (Instruction References):** Deterministic count of CPU instructions executed under Valgrind Cachegrind (`--cache-sim=no`). Less directly affected by CPU frequency than elapsed time, but does not measure hardware IPC or cache latency.
- **Megamorphic Call Site:** A virtual/abstract method call observing more concrete receiver classes than `opcache.jit_max_polymorphic_calls` (default `2`), which may affect specialization; no universal third-class exit rule.
- **Pareto Frontier:** A nondominated set for specified objectives, feasible alternatives and constraints; not established by this case study.
- **Saturated Trace Root:** A hot function (e.g., `ExpressionParser::parse()`) that already occupies dozens of compiled root/side traces before exit-counter saturation; adding new branches inside it typically increases aborts and regresses JIT performance (`ANTI-12`, `ANTI-13`).
- **Zend MM Size-Class Bin:** Fixed allocation bucket sizes in PHP's small-object allocator (`..., 96, 112, 128, 160, 192, 224, 256 B`). Crossing a boundary by 1 property (`5 → 6` props = `120 → 136 B`) jumps an entire 32-byte bin (`128 → 160 B`).

Historical ledger rows preserve the supplied SPEC-004 summaries, not fresh verification. Author-reported experiments must remain labeled as such; the official production, selective mutation and B3 verdict references are [E1–E3](../REFERENCES.md). For reproduction record source revision, dependency lock, corpus hashes, acceptance/digests, executable SHA-256 and php-src commit/build flags, machine/CPU, INI, Valgrind version and raw samples. See [References](../REFERENCES.md).
