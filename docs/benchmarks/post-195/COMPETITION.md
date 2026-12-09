# Post-PR #195 competitive snapshot

Production revision: `2cc6bcd42005e582de0c08d58eaf505c02a80604`. [Performance run 48201074377](https://github.com/KaririCode-PHP/parser/actions/runs/48201074377), dispatched December 8, 2026 (Recife local date; December 9 UTC). All ten jobs passed. PR #195 removed unnecessary copy-on-write separation in native token skipping; [its CI](https://github.com/KaririCode-PHP/parser/actions/runs/48197467184) killed both changed-line mutants. This is not a full-library mutation score.

## Results

The ADR-021 competition uses four engines, three frozen corpora, one engine per process, rotating order, CPU affinity, five rounds and five measured samples per process. The reported metric is the fastest measured corpus pass, not P50 or a confidence interval. Non-JIT lanes require a lead (with confirmation rounds when needed); JIT lanes report rather than enforce a lead. Values below are transcribed at log precision, not reconstructed raw samples.

| PHP | Mode | Corpus | KaririCode ms | nikic ms | Microsoft ms | Phpactor ms | Ratio to fastest other |
|---|---|---|---:|---:|---:|---:|---:|
| 8.4.28 | plain | own | 145.6 | 166.3 | 170.8 | 169.3 | 0.875 |
| 8.4.28 | plain | nikic | 53.4 | 58.5 | 55.9 | 55.7 | 0.958 |
| 8.4.28 | plain | symfony | 178.2 | 209.6 | 222.7 | 219.1 | 0.850 |
| 8.4.28 | opcache | own | 153.1 | 199.8 | 230.7 | 229.0 | 0.766 |
| 8.4.28 | opcache | nikic | 55.4 | 73.2 | 78.1 | 77.8 | 0.757 |
| 8.4.28 | opcache | symfony | 202.8 | 271.5 | 310.6 | 314.2 | 0.747 |
| 8.4.28 | jit | own | 182.2 | 166.7 | 260.4 | 263.4 | 1.093 |
| 8.4.28 | jit | nikic | 69.4 | 65.2 | 93.0 | 89.7 | 1.064 |
| 8.4.28 | jit | symfony | 239.0 | 227.5 | 348.0 | 356.5 | 1.051 |
| 8.5.13 | plain | own | 168.1 | 179.9 | 215.2 | 215.2 | 0.934 |
| 8.5.13 | plain | nikic | 62.3 | 63.8 | 72.1 | 72.4 | 0.977 |
| 8.5.13 | plain | symfony | 216.7 | 244.1 | 287.1 | 289.1 | 0.888 |
| 8.5.13 | opcache | own | 148.6 | 167.1 | 222.4 | 221.9 | 0.889 |
| 8.5.13 | opcache | nikic | 55.3 | 59.3 | 74.5 | 75.2 | 0.932 |
| 8.5.13 | opcache | symfony | 191.1 | 227.6 | 296.8 | 299.1 | 0.840 |
| 8.5.13 | jit | own | 112.2 | 109.0 | 185.2 | 184.5 | 1.029 |
| 8.5.13 | jit | nikic | 40.7 | 39.3 | 62.1 | 63.2 | 1.035 |
| 8.5.13 | jit | symfony | 149.6 | 149.8 | 244.8 | 248.8 | 0.999 |
| 8.6.0 | plain | own | 171.0 | 216.6 | 224.6 | 225.2 | 0.789 |
| 8.6.0 | plain | nikic | 62.8 | 78.2 | 76.1 | 76.1 | 0.826 |
| 8.6.0 | plain | symfony | 226.0 | 297.2 | 307.4 | 308.5 | 0.760 |
| 8.6.0 | opcache | own | 147.4 | 167.3 | 220.5 | 221.2 | 0.881 |
| 8.6.0 | opcache | nikic | 54.6 | 59.0 | 73.5 | 74.6 | 0.925 |
| 8.6.0 | opcache | symfony | 188.6 | 226.9 | 293.8 | 297.8 | 0.831 |
| 8.6.0 | jit | own | 127.1 | 128.4 | 220.9 | 221.6 | 0.990 |
| 8.6.0 | jit | nikic | 47.1 | 48.9 | 78.2 | 78.1 | 0.964 |
| 8.6.0 | jit | symfony | 169.5 | 183.5 | 306.2 | 310.5 | 0.924 |

KaririCode recorded the lowest observed time in 22/27 lanes: 18/18 without JIT, 4/9 with tracing JIT, and 9/9 on PHP 8.6. The 0.999 and 0.990 ratios are near ties; a minimum alone does not establish statistical superiority. The competitor set is the pinned ADR-021 set, not every PHP parser. The earlier statistical audit found different acceptance on own and Symfony for the tolerant forks; this snapshot does not independently establish equivalent acceptance for every engine. Consult the raw artifacts and common-subset rerun before making equivalent-workload claims.

## Instruction gate

PHP 8.4.28, non-JIT OPcache Cachegrind steady-pass ratios (KaririCode / nikic):

| Corpus | Ratio | Fewer instructions |
|---|---:|---:|
| nikic | 0.683633413 | 31.64% |
| symfony | 0.681763812 | 31.82% |
| own | 0.687942951 | 31.21% |

The unchanged ADR-021 gate passed. These are simulated instruction counts, not actual CPU cycles or elapsed-time gains.

## Remaining JIT investigation

The largest deficit is PHP 8.4 tracing on own (1.093), followed by nikic (1.064) and Symfony (1.051). PHP 8.5 tracing on own (1.029) and nikic (1.035) also trails. Verify the 8.6 leads and 8.5 Symfony near tie with paired independent rounds and equal acceptance. Compare JIT trace coverage, abort/exit behavior, typed property/parameter checks, span construction, cursor and Pratt hot paths against ADR-022 and prior negative experiments. Treat all hypotheses as unproven until measured. Preserve native types, API, diagnostics, identity, serialization, resource budgets and non-JIT performance.

## Evidence and limits

The jobs ran on different CPU models (AMD EPYC 9V45, 9V74, 7763 and Intel Xeon 6975P-C); compare engines within a job, not absolute timings across jobs. The machine-readable companion includes job IDs and CPU model for each lane. [Run artifacts](https://github.com/KaririCode-PHP/parser/actions/runs/48201074377) contain the workflow evidence. The [original statistical audit](../competitive-audit/README.md) remains an immutable account of production revision 0e1428b. Its P95/P99, lifecycle, memory, PDF and dashboard have not been remeasured here. No historical dataset, instruction baseline, quality gate or production implementation is changed.
