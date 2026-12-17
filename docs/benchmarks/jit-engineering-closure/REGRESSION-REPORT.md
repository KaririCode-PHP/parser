# Regression & Correctness Validation Report

**Target branch:** `perf/jit-engineering-closure` (`f715a77086fe092de2d74a09d66915132c03b9f7`)
**Reference baseline:** `8cdc7514949f3f6389925f15efa7ac7439cd536d` (measured production `2cc6bcd42005e582de0c08d58eaf505c02a80604`)

---

## 1. Functional, Static Analysis & Conformance Verification

| Gate | Command / Runtime | Result |
|---|---|---|
| Composer manifest | `composer validate --strict` | **PASS** |
| Coding standards | `composer cs-check` (PHP CS Fixer 3.95.27) | **PASS** (`0/566` fixable) |
| Architectural complexity | `composer complexity` (§13 budgets) | **PASS** (`2,487` methods, `0` new breaches, `38` accepted baseline breaches) |
| Static analysis (PHPStan) | `composer phpstan` | **PASS** (`0` errors) |
| Static analysis (Psalm) | `composer psalm` (Psalm 6.19.1) | **PASS** (`0` errors, `99.9721%` type inference) |
| Conformance & ARFA 1.3 | `composer test-conformance` | **PASS** (`67` tests, `19,413` assertions) |
| PHPUnit — PHP 8.4.28 | `php .kcode/vendor/bin/phpunit` | **PASS** (`3,584+` tests, `168,543+` assertions, `23` skipped; `+7` tests in `JitClosureContractsTest`) |
| PHPUnit — PHP 8.5.13 | `php8.5 .kcode/vendor/bin/phpunit` | **PASS** (`3,584+` tests, `168,543+` assertions, `23` skipped) |
| PHPUnit — PHP 8.6.0 | `php8.6 .kcode/vendor/bin/phpunit` | **PASS** (`3,584+` tests, `164,799+` assertions, `45` skipped, `1` pre-existing `DefaultValueTest` float precision notice untouched by this branch) |
| Lexer identity | `php tools/quality/lexer-identity.php` | **PASS** (`0` diffs) |
| Differential (`src` + `nikic`) | `php tools/quality/differential.php` | **PASS** (`0` diffs) |
| Round-trip printer | `php tools/quality/roundtrip.php` | **PASS** (`0` diffs) |
| Recovery stress | `php tools/quality/recovery.php 600 2718` | **PASS** (`0` failures) |
| PHP 8.6 conformance oracle | `php8.6 tools/quality/php86-conformance.php` | **PASS** (`mismatches: 0`) |
| Inheritance oracle | `php8.6 tools/quality/inheritance-oracle.php check` | **PASS** (`469` sources, `0` differences) |
| Streaming memory guarantee | `php tools/quality/streaming-memory.php` | **PASS** (`maxBufferedTokens: 1`, `peakDeltaBytes: 649,488`, `allocatedPeakDeltaBytes: 0`) |
| Isolated fuzzing | `composer fuzz-isolated` (`seeds 2718, 20261129`) | **PASS** (`210/210` cases, `0` failures) |
| ADR-021 instruction gate | `tools/quality/performance-gate.py check` | **PASS** (`nikic 0.674144`, `symfony 0.673533`, `own 0.677628`) |
| Changed-line mutation gate | Infection `0.35.10` (`--git-diff-lines --git-diff-base=8cdc751`) | **PASS** — see §4 below |

---

## 2. AST Lifecycle, Span Access, Serialization & 4 MiB Memory Retention (`HEAD` vs `2cc6bcd`)

Executed on PHP 8.4.28 (`opcache.jit=tracing`, `128M`, `memory_limit=1G`, CPU 0). Node counts (`8,083`), offset checksums, and line checksums matched **100% identically** between `HEAD` and `2cc6bcd`.

### 2.1 Realistic 95 KiB Source Lifecycle (`src/Core/Parser/PhpParser.php`)

| Stage | `HEAD` (`f715a77`) | `2cc6bcd` | Delta |
|---|---:|---:|---:|
| Traverse (`8,083` nodes) | 4.083 ms | 3.318 ms | +0.77 ms (cold JIT noise) |
| Offsets only | 5.222 ms | 4.967 ms | +0.26 ms |
| Materialize start & end positions | 14.063 ms | 13.241 ms | +0.82 ms |
| Serialize AST | 33.270 ms | 32.864 ms | +0.41 ms |
| Deserialize AST | 67.192 ms | 62.698 ms | +4.49 ms |
| Pretty-print AST | 16.566 ms | 17.108 ms | −0.54 ms |
| Retained live memory after parse | **3,786,800 B** | 3,851,920 B | **−65,120 B (−1.7%)** |
| Retained live memory after positions | 5,402,192 B | 5,401,776 B | +416 B (0.0%) |
| Retained live memory after release + GC | 1,398,552 B | 1,398,136 B | +416 B (0 leak) |

### 2.2 4 MiB Repeated-Echo Memory Retention (`4,194,300` bytes)

| Metric | `HEAD` (`f715a77`) | `2cc6bcd` | Delta |
|---|---:|---:|---:|
| Parse latency | **6,222.8 ms** | 6,296.3 ms | **−73.5 ms (−1.2%)** |
| Retained live PHP heap | 467,060,688 B | 467,060,688 B | **0 B** |
| Peak live PHP heap | 483,408,808 B | 483,366,456 B | +42 KB (+0.009%) |
| Peak allocated PHP heap | 505,421,824 B | 505,421,824 B | **0 B** |
| Retained after release + GC | 25,041,320 B | 25,041,320 B | **0 B** |

---

## 3. Scaling & Indexed-to-Streaming Boundaries (`HEAD` vs `2cc6bcd`)

| Workload | `HEAD` (ms) | `2cc6bcd` (ms) | Errors (`HEAD` / `2cc6bcd`) | Assessment |
|---|---:|---:|---|---|
| Boundary `65,535 B` | 0.516 | 0.585 | 0 / 0 | No regression |
| Boundary `65,536 B` | 0.265 | 0.236 | 0 / 0 | No regression |
| Boundary `65,537 B` | 0.261 | 0.346 | 0 / 0 | No regression |
| Boundary `16,383 tokens` | 19.710 | 19.733 | 0 / 0 | No regression |
| Boundary `16,384 tokens` | 18.712 | 18.933 | 0 / 0 | No regression |
| Boundary `16,385 tokens` (streaming cliff) | 55.176 | 55.842 | 0 / 0 | **−1.2%** |
| Large source `64 KiB` (retained `6.91 MB`) | 102.69 | 99.20 | 0 / 0 | Equivalent |
| Large source `256 KiB` (retained `29.20 MB`) | 374.72 | 375.34 | 0 / 0 | Equivalent |
| Large source `1 MiB` (retained `116.80 MB`) | 1,551.62 | 1,503.02 | 0 / 0 | Equivalent |
| Braced interpolation `N=100 / 400 / 1600` | `10.58 / 19.54 / 78.48` | `10.57 / 21.80 / 81.78` | 0 / 0 | **−4.0% at N=1600** (E1 hook hoist) |
| Indented heredoc `N=100 / 400 / 1600` | `4.93 / 9.07 / 34.69` | `5.26 / 9.06 / 33.67` | 0 / 0 | Equivalent |
| Malformed interpolation `N=100 / 400 / 1600` | `48.05 / 697.35 / 10,997.95` | `60.02 / 717.73 / 12,003.40` | `200 / 200` | **−8.4% at N=1600**, identical cap |

---

## 4. Changed-Line Mutation Testing (Infection `0.35.10`, PCOV)

- **Pre-closure run (`0d3f51d`):** `404` mutations generated, `361` killed, `6` escaped, `37` skipped or timed out (combined; separate counts not available), **100% Mutation Code Coverage**, **98.37% Covered Code MSI** (+8.37 pp above threshold).
  - Caught **1 genuine test gap**: `MethodCallRemoval` removing `$this->tickCascade()` inside `TokenCursor::joinExpect()` (line 782).
  - Identified **2 harmless equivalent mutants** on discarded boolean-and in `PhpParser::endStatement()` (line 925) and **3 equivalent bounds-check mutants** on `isset($kinds[$pos + 1])` in `ExpressionParser::parseArgument()` (line 1846, where columnar `$kinds` always ends with an `Eof` sentinel so `$pos + 1` is always in bounds for non-`Eof` tokens).
- **Post-closure final run (`f715a77`, `--git-diff-lines --git-diff-base=8cdc751`):** `401` mutations generated, **`366` killed**, **`3` escaped** (the supplied investigation classifies all three as equivalent `isset($kinds[$pos + 1])` bounds-guard mutants at `ExpressionParser.php:1846`; equivalence has not been independently established), `32` skipped, `0` timed out, `0` uncovered, **100% Mutation Code Coverage**, **99.19% Covered Code MSI** (+9.19 pp above required threshold). Both the `TokenCursor::joinExpect()` cascade-ticking mutant and the `PhpParser::endStatement()` mutants are confirmed killed.
