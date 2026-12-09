# Chapter 1 — Scientific Methodology & Deterministic Performance Gates

> **Core thesis:** Performance claims require controlled experiments, quantified uncertainty and correctness evidence appropriate to the claim.

---

## 1.1 Why Naive PHP Benchmarks Lie

Four important threats to validity are:

1. **Shared-process cross-contamination:** Comparing two parsers or two algorithms inside a single PHP process shares the OPcache JIT machine-code buffer, the process-wide `8,192` side-exit counter pool, and the Zend garbage collector's root buffer. Engine B may inherit runtime state left by Engine A; fresh processes reduce this threat.
2. **Silent JIT non-activation:** Setting `-d opcache.jit=tracing` does **not** guarantee JIT is running. Under CLI without `opcache.enable_cli=1` or when `opcache.jit_buffer_size=0`, `opcache_get_status(false)['jit']['enabled']` can read `true` while `['jit']['on']` is `false`.
3. **Cloud CPU burst noise:** Wall-clock timings on shared CI runners can fluctuate across commits depending on physical CPU SKU and turbo throttling. Treating a single `min_ms` sample as a verdict turns random noise into architectural regressions.
4. **Conflating memory metrics:** `memory_get_usage(false)` (live PHP heap), `memory_get_usage(true)` (Zend MM reserved slabs), and OS current RSS (`VmRSS`) and peak RSS (`VmHWM`) measure completely different quantities and cannot be interchanged.

---

## 1.2 The Four-Layer Measurement Stack (`ADR-021`)

To eliminate noise without blinding ourselves to real wall-clock latency, KaririCode Parser uses a four-layer evidence stack:

```mermaid
flowchart TD
    L1["Layer 1: Deterministic OPcache Cachegrind\n(valgrind --tool=cachegrind --cache-sim=no, p2 - p1)\nInstruction-count gate; not latency"] --> L2
    L2["Layer 2: Deterministic Tracing JIT Cachegrind\n(opcache.jit=tracing, p1 - p0)\nCatches OPcache-vs-JIT divergence (ANTI-15)"] --> L3
    L3["Layer 3: JIT Trace Forensics\n(opcache.jit_debug=0x3b000)\nCounts root/side traces, aborts, exit-counter saturation"] --> L4
    L4["Layer 4: Paired Rotated Wall-Clock Matrix\n(Separate processes, CPU affinity, bootstrap 95% CI)\nConfirms real elapsed latency across PHP 8.4 / 8.5 / 8.6"]
```

### Steady-State Subtraction (`p2 − p1` / `p1 − p0`)

A single Valgrind run mixes CLI startup, Composer autoloading, class loading, and JIT compilation with actual parsing work. Running the exact same binary twice — once with $N_0$ warm-up passes and once with $N_1 = N_0 + 1$ passes — and subtracting:

$$\text{Ir}_{\text{steady}} = \text{Ir}(N_0 + 1) - \text{Ir}(N_0)$$

estimates incremental instructions only if initialization and warm-up effects are stable. Compare adjacent differences across repeated runs and report drift; no fixed error bound is established [R7]. See [`examples/08-steady-state-instructions.sh`](../examples/08-steady-state-instructions.sh) and `tools/quality/performance-gate.py`.

---

## 1.3 Paired Statistical Protocol

For a controlled wall-clock comparison, freeze the input bytes, acceptance policy, PHP executable/build, dependencies, CPU and configuration. Use fresh processes, rotate variant order by round, retain the samples, and report uncertainty. Pinning restricts scheduling but does not guarantee an exclusive core; record contention and reject contaminated runs according to a declared policy. Warm-up is an empirical property, not a fixed number of passes [R1–R4].

The teaching harness [`bench.php`](../examples/bench.php) supports fresh-process-per-variant-per-round isolation (automatic when JIT is active), rotated order, a child execution-mode check, and optional JSON samples (`EBOOK_SAMPLES`). It reports nearest-rank percentiles and a 5,000-resample seeded percentile bootstrap interval for the median of paired ratios. These are exploratory estimates, particularly for P99 and small samples. It does not certify CPU exclusivity, frozen corpus acceptance, or steady-state JIT compilation; equivalence checks belong in each example. Do not treat its results as official parser benchmarks.

For a predeclared ±3% practical margin, an interval wholly inside [0.97, 1.03] supports practical equivalence under the experiment's assumptions; an interval crossing 1 does not by itself prove equivalence. Inconclusive results must remain inconclusive. The official post-197 CI is a different, minimum-sample protocol (Chapter 7).

## 1.4 Build Sensitivity: Why the Same PHP Patch Version Gives Different Ratios

A controlled crossover (`SPEC-004 §5.15`) revealed that the exact same PHP `8.4.28` patch version produced a `1.0 pp` shift in the `nikic` Cachegrind ratio between Debian and Ubuntu `php-builder` binaries (`0.703953` vs `0.693590` on identical Valgrind `3.22.0` and glibc `2.39`):

| Host / Binary Combination | KaririCode Ir | nikic Ir | Ratio |
|---|---:|---:|---:|
| Ubuntu `php-builder` PHP 8.4.28 on Ubuntu | `521.69 M` | `752.05 M` | `0.693683` |
| Ubuntu `php-builder` PHP 8.4.28 on Debian | — | — | `0.693590` |
| Debian PHP 8.4.28 on Ubuntu | `501.35 M` | `712.27 M` | `0.703953` |

**Takeaway:** Never compare measurements collected across different PHP compiler builds or hardware SKUs as if they were paired. Lock one canonical reference environment (`ADR-021`: Ubuntu 24.04 + `php-builder` PHP 8.4.28 + Valgrind 3.22.0).

---

## 1.5 Quality & Mutation Locks (`ADR-017`)

Speed optimizations that silently break edge cases are defects, not optimizations. Every accepted optimization in KaririCode Parser must simultaneously preserve:

- Corrective CI after Path B rejection: PHP 8.4: 3,595 tests, 168,741 assertions, 23 skipped; PHP 8.5: 3,595 tests, 168,742 assertions, 23 skipped. PHP 8.6 differential passed, not a claimed full suite.
- PHPStan (`level: max` + cognitive complexity `<= 15`), Psalm (`99.97%` inferred), ARFA 1.3 conformance (`ArfaConformanceTest`), and zero new `tools/complexity-baseline.json` breaches.
- Differential conformance against Zend & `nikic/php-parser` (`278/278` files, `0` diffs), pretty-printer round-trip (`278/278`), and error-recovery corpus (`252/252` invalid mutants, `100%` detected).
- **Changed-line Infection mutation gate (`>= 95%` Covered Code MSI)** — final independent PR #197 selective CI: 370 killed, 9 escaped, 23 time-skipped, 0 timeouts, 402 generated, 97.6253% covered MSI. The historical 99.19% and supplied Path B 71/71 are separate, not independent final results [E2, E3].

See [References](../REFERENCES.md) for R1–R7 and E2–E3.
