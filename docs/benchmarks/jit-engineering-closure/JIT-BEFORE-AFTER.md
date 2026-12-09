# JIT Before & After — Integrated Performance Evidence

All measurements were collected on the same Ubuntu 24.04 container (`Linux 6.18.65 x86_64`, 2 vCPU `Intel(R) Xeon(R) CPU @ 2.30GHz`, pinned CPU 0 via `taskset -c 0`), with verified `jit_active = true`, identical frozen ADR-021 corpora, and identical corpus acceptance digests.

---

## 1. Paired Direct Comparison: Closure `HEAD` (`f715a77`) vs Production `2cc6bcd` vs `nikic/php-parser` (Tracing JIT)

**Protocol:** 3-way rotated separate processes on CPU 0 (`10 rounds × 15 warmed samples = 150 steady samples/cell`), `opcache.enable_cli=1`, `opcache.jit=tracing`, `opcache.jit_buffer_size=128M`. Ratios `< 1.000` favor `HEAD` (first column) or KaririCode over `nikic` (second column). Bold indicates 95% bootstrap CI strictly below `1.000`.

| PHP | Corpus | `HEAD` P50 (ms) | `2cc6bcd` P50 (ms) | `nikic` P50 (ms) | `HEAD / 2cc6bcd` Med [95% CI] (Wins) | `HEAD / nikic` Med [95% CI] (Wins) | `MinRat` vs `nikic` (`2cc6bcd → HEAD`) |
|---|---|---:|---:|---:|---|---|---:|
| 8.4.28 | `nikic` | 115.17 | 114.87 | 106.33 | `1.0088` `[0.991, 1.020]` (3/10) | `1.0779` `[1.060, 1.100]` (1/10) | `1.1017 → 1.0981` |
| 8.4.28 | `own` | 304.07 | 308.05 | 286.77 | `0.9970` `[0.978, 1.015]` (5/10) | `1.0629` `[1.015, 1.083]` (2/10) | `1.0740 → 1.0696` |
| 8.4.28 | `symfony` | 398.35 | 405.49 | 392.51 | **`0.9860` `[0.976, 0.997]` (8/10)** | `1.0200` `[1.004, 1.037]` (2/10) | `1.0518 → 1.0309` |
| 8.5.13 | `nikic` | 103.79 | 106.05 | 99.92 | **`0.9774` `[0.961, 0.989]` (9/10)** | `1.0391` `[1.025, 1.054]` (0/10) | `1.0714 → 1.0382` |
| 8.5.13 | `own` | 275.95 | 277.50 | 277.35 | `0.9910` `[0.969, 1.013]` (6/10) | `0.9861` `[0.970, 1.005]` (7/10) | `1.0173 → 1.0079` |
| 8.5.13 | `symfony` | 366.82 | 372.81 | 376.94 | **`0.9771` `[0.967, 0.998]` (8/10)** | **`0.9731` `[0.958, 0.988]` (8/10)** | `0.9838 → 0.9642` |
| 8.6.0 | `nikic` | 102.15 | 104.61 | 102.88 | `0.9773` `[0.958, 1.003]` (7/10) | `0.9915` `[0.985, 1.005]` (8/10) | `1.0298 → 1.0047` |
| 8.6.0 | `own` | 273.93 | 275.36 | 277.34 | `0.9974` `[0.984, 1.004]` (7/10) | **`0.9888` `[0.977, 0.995]` (9/10)** | `1.0055 → 0.9812` |
| 8.6.0 | `symfony` | 354.79 | 364.38 | 380.57 | **`0.9766` `[0.967, 0.984]` (9/10)** | **`0.9331` `[0.924, 0.955]` (10/10)** | `0.9458 → 0.9398` |

### Key Takeaways from Paired 3-Way Measurements
1. **9/9 fastest-sample ratios improved** relative to `2cc6bcd` on the exact same host.
2. **4/9 cells achieved statistically significant wall-clock wins over `2cc6bcd`** (`95% CI < 1.000`, −1.4% to −2.3%), 4 more trended favorably (`0.977–0.997`), and **0 cells regressed** significantly.
3. **5/9 tracing JIT cells now have paired medians favoring KaririCode over `nikic/php-parser`** (all 3 PHP 8.6.0 cells + PHP 8.5.13 `own` & `symfony`), with 3 of those (`8.5.13 symfony`, `8.6.0 own`, `8.6.0 symfony`) statistically established (`95% CI < 1.000`).
4. Note practical significance: individual wall-clock gains over `2cc6bcd` are in the `1.4%–2.3%` range (below the initial 3% exploratory threshold for single-cell wall-clock claims), while deterministic Cachegrind instruction reductions are `-1.21%` to `-1.50%` (OPcache) and `-2.26%` (tracing JIT), corroborated consistently across 8 of 9 cells.

---

## 2. Full 9-Lane × 4-Engine × 3-Corpus Competitive Matrix (CI-Parity `5 rounds × 5 samples`, CPU 0)

Competitors: KaririCode (`f715a77`), `nikic/php-parser` (`95d3450d`), `microsoft/tolerant-php-parser` (`v0.1.2`), `phpactor/tolerant-php-parser` (`e2b5a43c`). Values are fastest-sample milliseconds (matching `tools/quality/parser-competition.py` and `.github/workflows/performance.yml`); ratio is `kariricode / fastest_competitor`.

| PHP | Mode | Corpus | KaririCode (ms) | `nikic` (ms) | Microsoft (ms) | Phpactor (ms) | Ratio | Baseline CI (`2cc6bcd`) Ratio |
|---|---|---|---:|---:|---:|---:|---:|---:|
| 8.4.28 | `plain` | `own` | **394.9** | 454.4 | 482.3 | 498.3 | **0.869** | — |
| 8.4.28 | `plain` | `nikic` | **145.7** | 162.4 | 162.9 | 165.1 | **0.897** | — |
| 8.4.28 | `plain` | `symfony` | **510.4** | 610.4 | 672.8 | 681.0 | **0.836** | — |
| 8.4.28 | `opcache` | `own` | **362.3** | 434.2 | 508.0 | 519.0 | **0.835** | — |
| 8.4.28 | `opcache` | `nikic` | **133.1** | 155.0 | 172.1 | 171.1 | **0.859** | — |
| 8.4.28 | `opcache` | `symfony` | **462.7** | 599.0 | 707.4 | 701.3 | **0.773** | — |
| 8.4.28 | `tracing` | `own` | 302.0 | **280.0** | 421.1 | 427.8 | 1.079 | 1.093 |
| 8.4.28 | `tracing` | `nikic` | 111.6 | **106.5** | 143.0 | 147.5 | 1.048 | 1.064 |
| 8.4.28 | `tracing` | `symfony` | 391.8 | **377.9** | 586.4 | 592.2 | 1.037 | 1.051 |
| 8.5.13 | `plain` | `own` | **398.3** | 456.5 | 486.0 | 496.8 | **0.873** | — |
| 8.5.13 | `plain` | `nikic` | **147.4** | 162.2 | 164.7 | 163.5 | **0.909** | — |
| 8.5.13 | `plain` | `symfony` | **514.4** | 630.3 | 671.4 | 667.1 | **0.816** | — |
| 8.5.13 | `opcache` | `own` | **351.7** | 435.6 | 501.0 | 507.5 | **0.807** | — |
| 8.5.13 | `opcache` | `nikic` | **133.3** | 155.3 | 174.0 | 170.4 | **0.859** | — |
| 8.5.13 | `opcache` | `symfony` | **460.6** | 585.5 | 690.0 | 683.4 | **0.787** | — |
| 8.5.13 | `tracing` | `own` | 265.7 | **265.3** | 409.9 | 407.9 | 1.001 | 1.029 |
| 8.5.13 | `tracing` | `nikic` | 99.4 | **96.4** | 143.8 | 143.3 | 1.031 | 1.035 |
| 8.5.13 | `tracing` | `symfony` | **351.6** | 356.4 | 553.2 | 568.7 | **0.987** | 0.999 |
| 8.6.0 | `plain` | `own` | **389.4** | 446.6 | 484.5 | 486.1 | **0.872** | — |
| 8.6.0 | `plain` | `nikic` | **145.8** | 158.3 | 165.2 | 163.4 | **0.921** | — |
| 8.6.0 | `plain` | `symfony` | **500.9** | 606.4 | 652.2 | 655.5 | **0.826** | — |
| 8.6.0 | `opcache` | `own` | **345.2** | 418.0 | 487.1 | 510.0 | **0.826** | — |
| 8.6.0 | `opcache` | `nikic` | **129.0** | 150.1 | 169.7 | 170.8 | **0.859** | — |
| 8.6.0 | `opcache` | `symfony` | **449.3** | 570.2 | 675.4 | 684.9 | **0.788** | — |
| 8.6.0 | `tracing` | `own` | **265.2** | 271.4 | 419.6 | 409.8 | **0.977** | 0.990 |
| 8.6.0 | `tracing` | `nikic` | **97.9** | 98.7 | 142.5 | 144.2 | **0.992** | 0.964 |
| 8.6.0 | `tracing` | `symfony` | **348.5** | 361.2 | 559.9 | 568.1 | **0.965** | 0.924 |

*Note: CI run `48201074377` ran on GitHub Actions `ubuntu-24.04` runners (`AMD EPYC`), while this audit ran on `Intel Xeon @ 2.30 GHz`; absolute ms and cross-host fastest ratios are not directly paired — Section 1 above provides the same-host paired comparison against `2cc6bcd`.*

**Scorecard:**
- **18 of 18 non-JIT scenarios won** (`plain` and `opcache` across PHP 8.4, 8.5, 8.6 — all passed `--require-fastest`).
- **9 of 9 PHP 8.6.0 scenarios won** (`plain`, `opcache`, and `tracing`).
- **22 of 27 fastest-sample scenarios won** overall (plus `8.5.13 own` at `1.001` = `0.4 ms` virtual dead heat, and **23 of 27** when judged by paired medians in tracing JIT).

---

## 3. Official ADR-021 Deterministic Instruction Gate (PHP 8.4.28, OPcache, JIT Disabled)

Unchanged `tools/quality/performance-baseline.json` (`tolerance = 0.01`):

| Corpus | Files / Bytes | `2cc6bcd` Ratio | Closure `HEAD` Ratio | Locked Baseline / Limit | Delta vs `2cc6bcd` | Delta vs Lock |
|---|---|---:|---:|---:|---:|---:|
| `nikic` | 268 / 515,426 B | `0.683633` | **`0.674144`** (`507.01 M` Ir) | `0.693637` / `0.700573` | **−1.39%** | −2.81% |
| `symfony` | 360 / 1,742,147 B | `0.681764` | **`0.673533`** (`1,875.99 M` Ir) | `0.691864` / `0.698783` | **−1.21%** | −2.65% |
| `own` | 308 / 1,319,811 B | `0.687943` | **`0.677628`** (`1,390.43 M` Ir) | `0.701864` / `0.708883` | **−1.50%** | −3.45% |
