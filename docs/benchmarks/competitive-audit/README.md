# Competitive performance audit

Production baseline `0e1428b2794c906e4c010ffb9152bdf091033a66`.
This audit compares syntax parsers on immutable corpora and separately
measures KaririCode's AST lifecycle, semantics, resource limits and caches.
The [engineering report](ENGINEERING-REPORT.md) covers these experiments and
qualifies the results by acceptance and representation. The
[latency report](LATENCY-REPORT.md) gives each corpus its own row.

| Deliverable | Contents |
|---|---|
| [Executive summary](EXECUTIVE-SUMMARY.md) | Competitive verdict and evidence limits |
| [Latency table](LATENCY-REPORT.md) | P50/P95/P99 and acceptance by runtime, corpus and engine |
| [Engineering report](ENGINEERING-REPORT.md) | Scorecard, JIT, AST lifecycle, historical, semantic, memory and correctness results |
| [Machine-readable CSV](results.csv) and [JSON](results.json) | Summaries, paired process ratios, spread, throughput, memory and sample distributions |
| [Dashboard](dashboard.html) | Offline filters for PHP build, runtime, corpus and metric |
| [Technical PDF](technical-report.pdf) | Consolidated technical report and measured figures |
| [Reproduction](REPRODUCIBILITY.md) | Environment setup, commands and analysis definitions |
| [Coverage and environment](EVIDENCE.md) | Version pins, evidence manifests and missing-evidence register |

The collectors reuse the PHP benchmark, corpus filter, instruction gate
and quality scripts. Historical source and competitor packages run unchanged.
The figures and tables are generated from the raw process records.

## Subsequent evidence and collector evolution

The original report, raw archive and checksums remain unchanged. See the [post-195 instruction gate](POST-195-INSTRUCTION-GATE.md) ([JSON](POST-195-INSTRUCTION-GATE.json)), [focused CoW evidence and statistical rerun plan](POST-195-REEXECUTION.md), [official post-195 snapshot](../post-195/COMPETITION.md) and [post-197 snapshot](../jit-engineering-closure/OFFICIAL-CI.md). The current collector supports explicit revisions and schema-2 resume validation; it does not retroactively certify older raw records.
