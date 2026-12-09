# Tracing JIT Root Causes — KaririCode Parser vs `nikic/php-parser`

**Revision range:** `8cdc7514949f3f6389925f15efa7ac7439cd536d` (measured production baseline `2cc6bcd42005e582de0c08d58eaf505c02a80604`) → `f715a77086fe092de2d74a09d66915132c03b9f7` (`perf/jit-engineering-closure`)
**Specification:** ARFA 1.3 / Spec V4.3.3
**Environment:** Ubuntu 24.04 container (`Linux 6.18.65 x86_64`), 2 vCPU `Intel(R) Xeon(R) CPU @ 2.30GHz` (AVX2), pinned CPU 0 (`taskset -c 0`), Valgrind `3.22.0`, PHP NTS `8.4.28`, `8.5.13`, `8.6.0`.

> **Hardware counter disclosure:** `linux-perf` is unavailable and `perf_event_paranoid = 2` inside this sandbox. All retired instruction counts (`Ir`) below come from Valgrind Cachegrind (`--cache-sim=no`) steady-state differences (`p1 − p0`). Simulated cache misses are never substituted for hardware performance counters.

---

## 1. The Tracing JIT Paradox

Without JIT (OPcache enabled, JIT disabled), KaririCode executes **31.6%–32.6% fewer retired instructions** than `nikic/php-parser` across all three frozen ADR-021 corpora:

| Corpus | Baseline `2cc6bcd` Ir ratio | Closure `HEAD` Ir ratio | Delta |
|---|---:|---:|---:|
| `nikic` (268 files, 515 KB) | `0.683633` | **`0.674144`** | −1.39% |
| `symfony` (360 files, 1.74 MB) | `0.681764` | **`0.673533`** | −1.21% |
| `own` (308 files, 1.32 MB) | `0.687943` | **`0.677628`** | −1.50% |

Yet under PHP 8.4.28 tracing JIT (`opcache.jit=tracing`, `128M`), `nikic/php-parser` still edges out KaririCode on wall-clock latency (`1.037–1.079` fastest-sample ratio, `1.020–1.078` paired median ratio), whereas PHP 8.5.13 reaches parity/leads on `own` and `symfony`, and PHP 8.6.0 gives KaririCode **9 of 9** wins.

---

## 2. Side-by-Side Execution Profile Under Tracing JIT (PHP 8.4.28, `nikic` Corpus)

Steady-state Cachegrind retired instructions (`p1 − p0`, warm-up included, `opcache.jit=tracing`):

| Execution Bucket | KC Baseline (`2cc6bcd`) | KC Final (`f715a77`) | Delta (KC) | `nikic/php-parser` | KC Final vs `nikic` |
|---|---:|---:|---:|---:|---:|
| **Total steady `Ir`** | **376.45 M** | **367.95 M** | **−8.50 M (−2.26%)** | **413.82 M** | **0.889× (−45.87 M)** |
| `jit_compiled_code` | 77.30 M (20.5%) | **78.41 M (21.3%)** | +1.11 M (+0.8 pp) | 141.38 M (34.2%) | −62.97 M |
| `zend_vm_interpreter` | 38.80 M (10.3%)* | **28.40 M (7.7%)** | −10.40 M | 32.69 M (7.9%) | **−4.29 M** |
| `object_lifecycle` | 40.38 M (10.7%) | 40.38 M (11.0%) | 0.00 M | 28.73 M (6.9%) | +11.65 M |
| `type_checks` | 33.52 M (8.9%) | 34.70 M (9.4%) | +1.18 M | 6.23 M (1.5%) | **+28.47 M (5.6×)** |
| `property_access_and_verify` | 33.70 M (9.0%) | 34.09 M (9.3%) | +0.39 M | 22.17 M (5.4%) | **+11.92 M (1.5×)** |
| `hash_and_arrays` | 32.94 M (8.8%) | 32.63 M (8.9%) | −0.31 M | 44.80 M (10.8%) | −12.17 M |
| `native_tokenizer` | 23.26 M (6.2%) | 23.39 M (6.4%) | +0.13 M | 23.43 M (5.7%) | −0.04 M |
| `memory_allocator` | 20.36 M (5.4%) | **19.77 M (5.4%)** | −0.59 M | 21.81 M (5.3%) | −2.04 M |
| `strings_and_memops` | 8.10 M (2.2%) | **6.83 M (1.9%)** | **−1.27 M (−15.7%)** | 4.40 M (1.1%) | +2.43 M |
| `class_constants_enums` | 3.86 M (1.0%) | **2.73 M (0.7%)** | **−1.13 M (−29.3%)** | 0.50 M (0.1%) | +2.23 M |
| `named_arguments` | 1.04 M (0.3%) | **0.61 M (0.2%)** | **−0.43 M (−41.3%)** | 0.00 M (0.0%) | +0.61 M |
| `coalesce_fallback` | 2.23 M (0.6%) | **0.57 M (0.2%)** | **−1.66 M (−74.4%)** | 7.15 M (1.7%) | **−6.58 M** |
| `jit_trace_runtime` | 4.51 M (1.2%) | 5.18 M (1.4%) | +0.67 M | 1.33 M (0.3%) | +3.85 M |

*\*Baseline `execute_ex` alone was `20.83 M` vs `9.72 M` in `nikic`.*

### Exact Per-Pass Helper Call Counts (Steady Callgrind, PHP 8.4.28 OPcache)

| Runtime Helper | KaririCode Calls / Pass | `nikic` Calls / Pass | Ratio |
|---|---:|---:|---:|
| `zend_verify_recv_arg_type_helper_SPEC` | 268,018 | 37,147 | 7.22× |
| `zend_assign_to_typed_prop` | 108,200 | 12,029 | 9.00× |
| `zend_check_and_resolve_property_or_class_constant_class_type` | 70,947 | 32,083 | 2.21× |
| `ZEND_FETCH_CLASS_CONSTANT` | 104,665 | 13,028 | 8.03× |
| `zend_objects_clone_members` | 36,225 | 0 | ∞ |
| `zend_handle_named_arg` | 17,955 | 0 | ∞ |
| `zend_hash_next_index_insert` | 230,424 | 17,921 | 12.86× |
| `ZEND_COALESCE` | 80,124 | 354,692 | 0.23× |

---

## 3. Five Principal Root Causes

### Root Cause 1 — Trace Density & Side-Exit Counter Exhaustion (Partially Reducible — Improved)
Tracing JIT telemetry (`opcache.jit_debug=0x3b000`, `opcache.jit_max_exit_counters = 8192` default):

| Metric (`8.4.28` `nikic` corpus) | KC Baseline | KC Final (E7) | Delta | `nikic/php-parser` |
|---|---:|---:|---:|---:|
| Root traces compiled | 416 | **439** | +23 | ~238 |
| Side traces compiled | 283 | 281 | −2 | ~185 |
| Total trace aborts | 952 | **780** | **−172 (−18.1%)** | ~160 |
| Blacklisted trace roots | 858 | **715** | **−143 (−16.7%)** | ~161 |
| Side-exit counter exhaustion aborts | 329 | **314** | −15 | **0** |
| Property-hook aborts (`StringInterpolation`) | 8 | **0** | **−8 (−100%)** | 0 |
| JIT code buffer used | 611.6 KiB | **646.8 KiB** | +35.2 KiB | 651.8 KiB |

`nikic/php-parser`'s LALR parser runs inside a single tight `while` loop (`ParserAbstract::doParse()`) indexing packed integer transition tables (`$this->action`, `$this->goto`). Tracing JIT compiles that loop into a compact super-trace representing **34.2% of total instructions** (`25.1%` in `doParse()` alone) with **zero** exit-counter exhaustion aborts. KaririCode's recursive-descent + Pratt parser distributes execution across ~60 grammar methods; polymorphic calls, enum constant fetches, and union handles consume side-exit slots until the `8192` cap triggers aborts.

### Root Cause 2 — Polymorphic `abstract class Node` Type Verification (Structural Pareto Frontier)
In Zend's JIT (`ext/opcache/jit/zend_jit_ir.c`), class type checks emit a fast-path pointer comparison `Z_OBJCE_P(val) == expected_ce`. When the declared type is `abstract class Node`, **no runtime instance ever has `ce == Node_ce`** — every concrete AST node is a subclass (`VariableNode`, `LiteralNode`, `BinaryNode`, etc.). Consequently, the fast-path guard fails **100% of the time**, falling into `zend_check_user_type_slow` / `zend_jit_verify_arg_slow` / `zend_jit_verify_return_slow` / `zend_verify_property_type`. On PHP 8.4.28, `type_checks` alone costs **34.70 M Ir (9.4%)** vs **6.23 M Ir (1.5%)** in `nikic` (+28.47 M Ir).

### Root Cause 3 — Immutable Value Objects & Typed Property Writes (Structural Pareto Frontier)
Parsing the 268-file `nikic` corpus constructs `33,628` immutable AST nodes and clones `36,225` `Span` templates (`Span::over()` / `Span::mergePacked()`). Combined `object_lifecycle` (40.38 M) + `property_access_and_verify` (34.09 M) totals **74.47 M Ir (20.2%)** vs **50.90 M Ir (12.3%)** in `nikic` (+23.57 M Ir). These C runtime helpers have lower IPC (pointer chasing, memory writes, class-entry table lookups) than `nikic`'s integer array arithmetic in JIT native code, explaining why KaririCode takes ~4–8% longer wall-clock on PHP 8.4 despite executing **11.1% fewer retired instructions** under tracing JIT.

### Root Cause 4 — Reducible Hot-Path Helper Calls (Eliminated in E1–E7)
Baseline profiling exposed high-frequency C-helper calls that were **not** required by language or type contracts:
- `zend_handle_named_arg`: `17,955` calls/pass from hot-path named arguments in `Span::merge()` / `NativeTokenStream::project()`.
- `ZEND_FETCH_CLASS_CONSTANT`: `104,665` calls/pass from repeated `TokenKind::*` enum lookups inside tight loops and `TokenCursor` predicates.
- `ZEND_COALESCE` + `??` on columnar arrays: forced polymorphic fallback checks in `TokenCursor`, `ExpressionParser`, `PhpParser`, and `Node::extent()`.
- Property-hook aborts (`8` aborts) from `$t->span->start` read inside the `StringInterpolation::fragmentTokens()` loop.
- `FAST_CALL` (`try/finally`) trace aborts in `ExpressionParser::parseTarget()`.
- Double `Span|int` union boundaries (`expectHandle()` + `join()`, `previousHandle()` + `join()`).

### Root Cause 5 — Cross-Version Runtime Evolution (PHP 8.4 → 8.5 → 8.6)
Direct OPcache SSA (`opcache.opt_debug_level=0x20000`) and JIT IR (`opcache.jit_debug=0x1000000`) inspection across the three exact PHP builds explains why identical KaririCode source improves dramatically across PHP releases:

1. **Union-type trace consolidation (PHP 8.5 / 8.6 vs 8.4):** `Span|int` union calls compile into **1 unified trace** in PHP 8.5/8.6 vs **3 fragmented traces** in PHP 8.4.
2. **Streamlined type-check helper calls (PHP 8.5 / 8.6):** `Node` parameter/return verification lowers from `CALL/4` to `CALL/3` in JIT IR.
3. **Tailcall VM dispatch (PHP 8.6):** `execute_ex` drops from `20.83 M Ir` (8.4) to `16.74 M Ir` (8.6) for interpreter fallback paths.
4. **Private-method `THIS` devirtualization (PHP 8.6):** Private calls emit `DO_UCALL` returning `T` directly rather than `V` + `QM_ASSIGN`, reducing frame setup overhead across recursive-descent parser methods.
5. **Default loop threshold:** `opcache.jit_hot_loop` changed from `64` (8.4) to `61` (8.5/8.6).
6. **Asymmetric visibility check (`public private(set)`):** On PHP 8.6, `zend_asymmetric_property_has_set_access` accounts for `2.55 M Ir` vs `0` in `nikic` (which does not use PHP 8.4 asymmetric visibility).
