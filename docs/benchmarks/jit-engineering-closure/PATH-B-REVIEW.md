# Path B — rejected candidate and compatibility closure

Base production revision: `4775254dcbee3190ec5e8f0b300cef2200852b83` (PR #197). Supplied mail patch SHA-256: 4cc7823b8675275338e649700becd00ceef3f3e021681e52f3ed19c9e6066e61. All six base blob prefixes matched. The five production/test blobs of the supplied candidate were reconstructed exactly. SPEC-004 is deliberately recorded as a pending experiment instead of a proven optimization.

## Supplied experiment summaries

| Candidate | Supplied outcome |
|---|---|
| B1 iterative Pratt operator stack | Rejected: +2.2% non-JIT Ir, +4–11% tracing latency |
| B2a inline arrow/leaf-RHS paths | Rejected: aborts 780→895; exit exhaustions 314→330 |
| B3 clean-bag cursor span fusion | Candidate: tracing Ir 367.95M→364.15M (-1.03%), trace runtime 5.18M→4.31M, side exits 2740→2598 |
| B4 leaf early return | Rejected: P50 116.59→124.52 ms; aborts 836→1001 |
| B5/B5b additional guards | Rejected: fewer compiled roots, tracing Ir 364.15M→367.21M |

B3 supplied non-JIT instruction ratios: nikic 0.673509, Symfony 0.672264, own 0.676935. Supplied paired tracing ratios against production 4775254 / nikic:

| PHP | Corpus | Candidate / production | Candidate / nikic |
|---|---|---:|---:|
| 8.4.28 | own | 0.9932 | 1.0598 |
| 8.4.28 | nikic | 1.0101 | 1.0641 |
| 8.4.28 | symfony | 0.9813 | 0.9834 |
| 8.5.13 | own | 1.0108 | 1.0091 |
| 8.5.13 | nikic | 0.9992 | 1.0356 |
| 8.5.13 | symfony | 0.9768 | 0.9254 |
| 8.6.0 | own | 1.0063 | 0.9592 |
| 8.6.0 | nikic | 1.0004 | 0.9771 |
| 8.6.0 | symfony | 0.9880 | 0.9379 |

The supplied SPEC amendment reports 3,595 tests, 168,736 assertions and 71/71 changed-line mutants killed. No raw benchmark samples, profiles or mutation artifacts were supplied; these are author-reported results only. The paired ratios are mixed and the reported improvements are below the previous 3% practical margin. Do not infer that further architectural improvements are impossible.

## Blocking compatibility concern

`Span::merge()` shares selected Position objects when its operands are not both backed by the same unmaterialized SourceLines. `StringInterpolation::fragmentTokens()` reads the outer span's start, materializing both endpoints even on valid, diagnostic-free input. A parent assignment whose RHS is that string therefore shares endpoint objects in the baseline. B3's `spanAfter()` uses an offset-only clone without considering the RHS span representation. Equal offsets do not establish identical serialized reference topology.

A focused PHP 8.4.24 model of the relevant merge logic (not a full parser run) reproduced this distinction. For a three-span graph with identical offsets, baseline start/end sharing was true/true and serialized length 413 B; candidate sharing false/false and 543 B. The difference survives serialization round-trip. This model uses small equivalent Position/SourceLines classes. The added integration regression exercises a real interpolated assignment and both endpoint identities before and after serialization. Its result is pending independent CI.

The optimization must preserve the original span/extent selection, backing representation and observable reference graph on all valid and malformed paths. A clean diagnostic bag alone is not proof of that condition. Do not merge until verified. Avoid reverting unrelated safeguards or tuning the tests for the candidate. If the benefit cannot be retained safely, reject the candidate rather than weakening contracts.

## Acceptance conditions

Run the integration regression against production and candidate, compare full AST serialization and identity graphs including nested interpolations and groups, dead operands, comments and recovery; run the existing PHP 8.4–8.6 gates, changed-line mutation and unchanged instruction lock. Only then repeat paired timing against 4775254 on matching acceptance and hardware. The official post-197 benchmark remains the verified production reference.


## Independent CI verdict and correction

[CI 48295523213](https://github.com/KaririCode-PHP/parser/actions/runs/48295523213) tested original staged candidate `b03e1b375727a704534474752af0ae81c7f09d39`. PHP 8.4 and 8.5 suites failed on `JitClosureContractsTest::testCleanInterpolatedAssignmentPreservesSharedSpanEndpoints` (line 256: objects did not share identity). The PHP 8.4 preflight reported 3,597 tests, 168,771 assertions, one failure and 23 skips; PHP 8.5 reported 168,772 assertions with the same failure. PHP 8.6 differential and dependency review passed. Selective mutation was skipped because the preflight failed. This confirms the compatibility counterexample in the integrated parser, not merely the isolated model.

Decision: reject B3 rather than weaken the identity contract or add speculative bookkeeping to preserve an unverified sub-3% performance gain. Restore the exact three production blobs from the approved base and remove the candidate-only clean flag and spanAfter/joinAfter tests. Retain the independent interpolation identity and serialization regression and the supplied four streamed parenthesized-operand cases. The new revision changes no production files relative to main. Its CI is required to establish the restored behavior; no new speedup or mutation result is claimed. The README remains the concise verified post-197 snapshot. Further span-dispatch research requires a representation-preserving design and paired evidence before implementation acceptance.
