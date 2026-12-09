# Post-195 official instruction-gate evidence

Measured production: `2cc6bcd42005e582de0c08d58eaf505c02a80604`.

PHP 8.4.28, Valgrind Cachegrind, ADR-021 frozen corpora. Both official
runs passed the instruction gate. The following ratios are transcribed
from the job verdict logs; they are not new local measurements.

| Corpus | Pre-fix ratio | Post-fix ratio | Ratio reduction | Fewer instructions vs nikic (post-fix) |
|---|---:|---:|---:|---:|
| nikic | 0.689021534 | 0.683631682 | 0.782% | 31.637% |
| symfony | 0.683630332 | 0.681763283 | 0.273% | 31.824% |
| own | 0.696008567 | 0.687947037 | 1.158% | 31.205% |

- [Before: run 48182578843](https://github.com/KaririCode-PHP/parser/actions/runs/48182578843)
- [After: run 48198495146](https://github.com/KaririCode-PHP/parser/actions/runs/48198495146)
- [Post-fix raw artifact](https://github.com/KaririCode-PHP/parser/actions/runs/48198495146/artifacts/16233929043)

The ratios compare instruction counts, not elapsed time. The jobs are
separate runs; do not treat the difference as a paired measurement or
claim it entirely as a causal effect of the fix. No ADR-021 baseline
or threshold was changed.

The competition job was skipped on the ordinary push that produced these
instruction-gate results. A subsequent official manual run completed all ten
jobs at the same production revision: [post-195 competitive snapshot](../post-195/COMPETITION.md).
The [post-197 snapshot](../jit-engineering-closure/OFFICIAL-CI.md) records a
later revision. These are minimum-pass comparisons, not a replacement for the
historical paired statistical audit or a new lifecycle/percentile audit.
