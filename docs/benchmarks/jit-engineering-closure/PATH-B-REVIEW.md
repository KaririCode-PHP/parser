# Path B — rejected candidate and compatibility closure

Base production revision: `4775254dcbee3190ec5e8f0b300cef2200852b83` (PR #197). Supplied mail patch SHA-256: 4cc7823b8675275338e649700becd00ceef3f3e021681e52f3ed19c9e6066e61. All six base blob prefixes matched. The five production/test blobs of the supplied candidate were reconstructed exactly. The experiment was initially staged for review, then rejected after independent CI reproduced the identity regression. SPEC-004 records that decision, not a production optimization.

## Supplied experiment summaries

| Candidate | Supplied outcome |
|---|---|
| B1 iterative Pratt operator stack | Rejected: +2.2% non-JIT Ir, +4–11% tracing latency |
| B2a inline arrow/leaf-RHS paths | Rejected: aborts 780→895; exit exhaustions 314→330 |
| B3 clean-bag cursor span fusion | Rejected in independent review; supplied measurements: tracing Ir 367.95M→364.15M (-1.03%), trace runtime 5.18M→4.31M, side exits 2740→2598 |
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

## Reproduced compatibility defect

`Span::merge()` has distinct paths for spans backed by the same unmaterialized SourceLines, two packed spans, and the general fallback. The general fallback constructs a span with the selected existing Position objects. `StringInterpolation::fragmentTokens()` reads the outer span's start, materializing both endpoints even on valid, diagnostic-free input. A parent assignment whose RHS is that string therefore shares endpoint objects in the baseline. B3's `spanAfter()` uses an offset-only clone without considering the RHS span representation. Equal offsets do not establish identical serialized reference topology.

A focused PHP 8.4.24 model of the relevant merge logic (not a full parser run) reproduced this distinction. For a three-span graph with identical offsets, baseline start/end sharing was true/true and serialized length 413 B; candidate sharing false/false and 543 B. The difference survives serialization round-trip. This model uses small equivalent Position/SourceLines classes. The added integration regression exercises a real interpolated assignment and both endpoint identities before and after serialization. It failed on the original candidate and passed on the corrective revision, as documented below.

The optimization must preserve the original span/extent selection, backing representation and observable reference graph on all valid and malformed paths. A clean diagnostic bag alone is not proof of that condition. Do not merge until verified. Avoid reverting unrelated safeguards or tuning the tests for the candidate. If the benefit cannot be retained safely, reject the candidate rather than weakening contracts.

## Conditions for reconsidering a future candidate

A future production optimization must pass the integration regression, preserve full AST serialization and identity graphs including nested interpolations and groups, dead operands, comments and recovery, and pass the existing PHP 8.4–8.6 gates, changed-line mutation and unchanged instruction lock. Only then repeat paired timing against 4775254 on matching acceptance and hardware. These requirements concern a future implementation, not the current test-only closure. The [official post-197 benchmark](OFFICIAL-CI.md) remains the verified production reference.


## Independent CI verdict and correction

[CI 48295523213](https://github.com/KaririCode-PHP/parser/actions/runs/48295523213) tested original staged candidate `b03e1b375727a704534474752af0ae81c7f09d39`. PHP 8.4 and 8.5 suites failed on `JitClosureContractsTest::testCleanInterpolatedAssignmentPreservesSharedSpanEndpoints` (line 256: objects did not share identity). The PHP 8.4 preflight reported 3,597 tests, 168,771 assertions, one failure and 23 skips; PHP 8.5 reported 168,772 assertions with the same failure. PHP 8.6 differential and dependency review passed. Selective mutation was skipped because the preflight failed. This confirms the compatibility counterexample in the integrated parser, not merely the isolated model.

Decision: reject B3 rather than weaken the identity contract or add speculative bookkeeping to preserve an unverified sub-3% performance gain. Restore the exact three production blobs from the approved base and remove the candidate-only clean flag and spanAfter/joinAfter tests. Retain the independent interpolation identity and serialization regression and the supplied four streamed parenthesized-operand cases. The new revision changes no production files relative to main. Its corrective CI establishes the restored behavior (below); no new speedup or mutation result is claimed. The README remains the concise verified post-197 snapshot. Further span-dispatch research requires a representation-preserving design and paired evidence before implementation acceptance.

## Corrective CI acceptance

[CI 48296576798](https://github.com/KaririCode-PHP/parser/actions/runs/48296576798) passed on corrective revision `1c03744d1bd00e449ec35797413edbc85d0e396c`.

| Validation | Result |
|---|---|
| [PHP 8.4 complete suites](https://github.com/KaririCode-PHP/parser/actions/runs/48296576798/job/148277469031) | 3,595 tests; 168,741 assertions; 23 skipped; no failures |
| [PHP 8.5 complete suites](https://github.com/KaririCode-PHP/parser/actions/runs/48296576798/job/148277468888) | 3,595 tests; 168,742 assertions; 23 skipped; no failures |
| PHP 8.5 lowest dependencies | Passed |
| PHP 8.6 differential | Passed |
| PHPStan, Psalm, style and complexity gates | Passed |
| Interpolated-assignment endpoint identity and serialization | Passed |
| Streamed parenthesized-operand regression (four cases) | Passed |
| Dependency review | Passed |
| [Integration quality verdict](https://github.com/KaririCode-PHP/parser/actions/runs/48296576798/job/148278748121) | Passed; mutation scope: none |

The final production tree is identical to the approved base `c37bc4ec2819cc0204ca5910bc035663f7e6f9b6`; the correction retains only tests and documentation. Selective and distributed mutation jobs were skipped under the existing scope policy, not because of a failing gate. The previous production benchmark remains applicable to the unchanged implementation, but no fresh benchmark was executed for this closure. Path B is closed as a rejected optimization with retained regression coverage.
