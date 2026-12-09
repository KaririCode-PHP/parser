# Final Engineering Verdict — JIT Engineering Closure

**Branch:** `perf/jit-engineering-closure` (`f715a77086fe092de2d74a09d66915132c03b9f7`)
**Production Baseline:** `2cc6bcd42005e582de0c08d58eaf505c02a80604` (consolidated `main` `8cdc7514949f3f6389925f15efa7ac7439cd536d`)

---

## 1. Executive Summary

1. **Gap reproduced and explained:** Independent paired reproduction confirmed the PHP 8.4.28 tracing JIT deficits and PHP 8.5.13 `nikic`-corpus deficit on `2cc6bcd`. Root-cause profiling (`Cachegrind` under tracing JIT, `opcache.jit_debug=0x3b000`, `opcache.opt_debug_level=0x20000`, and JIT IR dumps) established both the **reducible overhead** (hot-path named arguments, property-hook loop aborts, `try/finally` `FAST_CALL` aborts, `COALESCE`/enum constant fetches, and double `Span|int` union boundaries) and the **irreducible PHP 8.4 Pareto frontier** (`abstract class Node` polymorphic type checks `+28.5 M Ir` and immutable `Node`/`Span` value objects `+23.6 M Ir`).
2. **Six validated optimizations accepted (E1, E2, E4, E5, E6, E7); one rejected (E3a):**
   - **ADR-021 deterministic instructions (OPcache, JIT disabled):** improved across all three frozen corpora — `nikic` `0.683633 → 0.674144` (**−1.39%**), `symfony` `0.681764 → 0.673533` (**−1.21%**), `own` `0.687943 → 0.677628` (**−1.50%**).
   - **Tracing JIT instructions (PHP 8.4.28 `nikic`):** dropped `376.45 M → 367.95 M Ir` (**−2.26%**, ratio vs `nikic` `0.910× → 0.889×`), JIT-compiled native share rose `20.5% → 21.3%`, trace aborts dropped `952 → 780` (**−18.1%**), blacklists dropped `858 → 715` (**−16.7%**), and property-hook aborts dropped `8 → 0`.
   - **Same-host paired tracing JIT (`HEAD` vs `2cc6bcd`, `10×15`):** `HEAD` improved `min_ratio` vs `nikic` in **9/9 cells**, achieved statistically significant wall-clock speedups (`95% CI < 1.000`, `−1.4%` to `−2.3%`) in **4/9 cells** (`8.4 symfony`, `8.5 nikic`, `8.5 symfony`, `8.6 symfony`), trended favorably in 4 more; PHP 8.4 `nikic` had an inconclusive +0.88% paired median change (`95% CI 0.9911–1.0195`). No statistically established latency regression was observed in these nine cells.
   - **Full 9-lane × 4-engine competitive matrix (`kariricode`, `nikic`, `microsoft`, `phpactor`):** **18/18 non-JIT leads preserved** (`0.773–0.921`), **9/9 PHP 8.6.0 wins**, **5/9 tracing JIT paired-median leads over `nikic`** (all 3 PHP 8.6 cells + PHP 8.5 `own` & `symfony`), with PHP 8.4 fastest-sample ratios of `symfony 1.037`, `nikic 1.048`, `own 1.079`. These fastest-sample results are separate from the paired medians.
3. **Zero regressions in correctness, memory, or quality gates:** All `3,584+` PHPUnit tests pass on PHP 8.4, 8.5, and 8.6; `lexer-identity`, `differential`, `roundtrip`, `recovery`, `php86-conformance`, `inheritance-oracle` (`469/469`), `streaming-memory`, `fuzz-isolated` (`210/210`), PHPStan (`0`), Psalm (`0`), complexity (`0` new breaches), CS-check (`0`), and ARFA 1.3 conformance (`67/67`) all pass. 4 MiB retained live memory and peak allocated heap match `2cc6bcd` to the exact byte (`0 B` delta).

---

## 2. Responsibly Supported Claims vs Unsupported Claims

### Supported by Evidence
- KaririCode is the fastest pure-PHP parser across **all 18 non-JIT scenarios** (plain PHP and OPcache without JIT across PHP 8.4, 8.5, 8.6) against `nikic/php-parser`, `microsoft/tolerant-php-parser`, and `phpactor/tolerant-php-parser`, executing **32%–33% fewer retired instructions** than `nikic`.
- Under **PHP 8.6.0 tracing JIT**, KaririCode outperforms all three competitors across all three frozen corpora (statistically established on `own` `[0.977, 0.995]` and `symfony` `[0.924, 0.955]`; 8/10 round wins on `nikic` `0.992`).
- Under **PHP 8.5.13 tracing JIT**, KaririCode leads `nikic` on `symfony` (`0.973`, `[0.958, 0.988]`), reaches parity/slight lead on `own` (`0.986` median / `1.001` fastest), and narrows `nikic` to `+3.9%` median (`1.031` fastest).
- Under **PHP 8.4.28 tracing JIT**, KaririCode narrows the paired-median gaps on `symfony` and `own`; on `nikic` the paired-median ratio moves from `1.0719` to `1.0779` (inconclusive candidate-versus-baseline change). Remaining deficits are `symfony +2.0%`, `own +6.3%`, `nikic +7.8%` while outperforming Microsoft and Phpactor tolerant parsers by `1.3×–1.5×`.

### Not Supported (Explicitly Disclaimed)
- KaririCode does **not** beat `nikic/php-parser` in every PHP 8.4.28 tracing JIT workload, nor on PHP 8.5.13 `nikic` corpus.
- Individual wall-clock gains of `HEAD` over `2cc6bcd` (`1.4%–2.3%`) are below a 3% single-cell wall-clock practical-significance threshold; the case for merging rests on the combined, consistent improvement across deterministic instructions (`−1.2%` to `−2.3%`), trace stability (`−18%` aborts), zero memory/API/complexity cost, and 4 statistically significant paired wall-clock improvements without a statistically established regression in those nine paired cells.
- Hardware PMU counters (cycles, IPC, branch mispredictions, hardware cache misses) were not available in this sandbox and are not claimed.

---

## 3. Final Disposition

**ACCEPT & CONSOLIDATE** `perf/jit-engineering-closure` (commits `aa55dff` through `f715a77` plus documentation) and **STOP** further micro-optimization of the syntax pass for PHP 8.4 tracing JIT. Remaining PHP 8.4 overhead lies on the architectural Pareto frontier (`Node` polymorphism and immutable `Span` value objects) and is already resolved natively by PHP 8.5/8.6 runtime improvements.
