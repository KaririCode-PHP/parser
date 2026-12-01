# P0 acceptance ledger

Spec V4.3.3 — revision-scoped evidence and acceptance obligations.

**Evidence cutoff:** 2026-12-01. **Integral P0 certification: pending.**
**Recorded main:** `4652de33285b50ed08a01013cd2a30ac557cae9e` (PR #124).

This ledger records observed outcomes and outstanding acceptance requirements, not a release waiver. The detailed working inventory and P0–P2 checklist live in the [planning branch](https://github.com/KaririCode-PHP/parser/blob/planning/parser-evolution-checklist/docs/quality/parser-evolution-checklist.md). The planning checklist is mutable; evidence links here identify immutable revisions and runs. Do not infer the current head is green from these historical results.

## 1. Verified evidence

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [46691549462](https://github.com/KaririCode-PHP/parser/actions/runs/46691549462) | `4652de33285b50ed08a01013cd2a30ac557cae9e` | Normal main CI | PHP 8.4 composite gates and PHP 8.5 lowest dependencies passed. Each full suite: 1,979 tests, 126,894 assertions. Dependency Review and optional diagnostics skipped on push. |
| [46676367705](https://github.com/KaririCode-PHP/parser/actions/runs/46676367705) | `7a953e91a19912c52c973fd454d83e5a21cf1183` | Prior normal main CI | Passed; 1,979 tests, 126,886 assertions, 12,753 mutants, 11,619 test kills, 1,010 escaped. |
| [46678973850](https://github.com/KaririCode-PHP/parser/actions/runs/46678973850) | `12e68525423c27a70dedd4a6e5371b02fe19f430` | PR #123, traced comparison | CI passed, but one missing mutant and 72 status transitions; parity not established. Reference 12,753, distributed 12,752. |
| [46678973984](https://github.com/KaririCode-PHP/parser/actions/runs/46678973984) | `12e68525423c27a70dedd4a6e5371b02fe19f430` | Strict 5s/15s diagnostic | Both exit zero; strict MSI 91.67% and 91.66%; residuals remain. No acceptance substitution. |
| [46689231946](https://github.com/KaririCode-PHP/parser/actions/runs/46689231946) | `d0501c5140baa89a2823c43290e4e71557478af2` | PR #124 independent six-runner pilot | Both preflight jobs and six shards passed. Measured-history plan, 333.628 s critical path, reference not compared. |

### Mutation outcomes

Counts and metric definitions remain distinct. Normal MSI includes timeouts/errors according to Infection; strict MSI excludes timeout credit, but errors may still count as detections. Test kills are reported separately. An exit code of zero or rounded MSI is not a proof of absence of semantic defects.

| Metric | Normal main 4652de3 | Strict 5s (prior PR) | Strict 15s (prior PR) | Six-runner diagnostic |
|---|---:|---:|---:|---:|
| Generated | 12753 | 12753 | 12753 | 12754 |
| Test kills | 11607 | 11616 | 11606 | 11601 |
| Escaped | 1010 | 1010 | 1010 | 1011 |
| Errors | 80 | 54 | 84 | 84 |
| Timeouts | 41 | 51 | 53 | 57 |
| Skipped | 15 | 22 | 0 | 1 |
| MSI / covered MSI | 92.07% | 91.67% | 91.66% | 92.07% (normal adapter) |
| Mutation coverage | 100% | 100% | 100% | 100% |
| Execution seconds (approx.) | 1229 | 1919 | 2064 | 333.628 (critical path) |

All listed populations reconcile arithmetically. Syntax errors, uncovered and ignored are zero in the shown counts. The normal run uses the two-worker five-second full-source configuration, threshold 90/90; no change is authorized by the benchmarks. The 15s strict diagnostic eliminated skips but increased errors and duration; 13 of 22 baseline skips moved to timeout, and 9 are absent from residual text, which does not establish a kill. No claim of strict equivalence across runs.

The traced comparison identified missing native mutant `bfcc675c41da8fe4a212aceee8c270c8` in `src/Semantic/ConstantExpressionRules.php` (LogicalAndAllSubExprNegation). The separate six-runner pilot cannot establish whether the same mutant is present because trace comparison is absent. See [mutation orchestration](mutation-orchestration.md).

## 2. Acceptance obligations

- [ ] **P0-EVIDENCE** — maintain current ledger, README, QD, SPEC and traceability map; validate and merge documentation. Implementation and evidence reconciliation are not final approval.
- [ ] **P0-MUTATION** — reproduce and classify each meaningful surviving mutant with independent behavior oracles; justify individual equivalence only with reviewed evidence. No threshold reduction or blanket exclusions.
- [ ] **P0-STABILITY** — explain missing/extra identities, errors, timeouts and skips; reconcile strict evidence on the target revision. The independent pilot remains diagnostic.
- [ ] **P0-AST** — observe each NodeKind or prove alternative representation; validate children, traversal, spans, immutability and round-trip in the supported corpus.
- [ ] **P0-PHP85** — certify target PHP 8.4 and 8.5 against version-specific Zend and nikic fixtures; current 8.5 support remains partial.
- [ ] **P0-PHP86** — normative feature inventory, version gates, syntax/AST/semantic/printer support and target-specific oracles; no complete support claim yet.
- [ ] **P0-ALGEBRA** — verify domain laws, transfer monotonicity and fixed-point convergence under stated preconditions; finite matrices are not universal proofs.
- [ ] **P0-RESOURCE** — verify cancellation, hostile inputs, budgets and host isolation; measure reproducible throughput, RSS and latency.
- [ ] **P0-RELEASE** — exact reviewed revision, integral certification, required checks, independent G3 review, upstream code registry and release checklist.

See [capability acceptance map](capability-acceptance-map.md) for source/test traceability, ownership roles and concrete closure evidence.

## 3. Certification boundaries

`tools/quality/p0-certification.py` is the consumer's executable certification workflow; it requires all stages, observed NodeKinds or verified alternative representations, matching strict manifests and reconciled counts, and no unresolved residuals. Running normal CI or its unit tests does not establish this verdict. Preserve the same-revision provenance checks.

Branch main is reported protected, but the accessible branch response does not establish enabled required-status checks; detailed protection API access was forbidden. Repository administrator must confirm blocking checks, including required quality, lowest dependencies and dependency review. Independent G3 review and the released upstream error-code claim remain separate dependencies; do not assert their completion.

Historical baseline: PR #85 (89.48%, run 46494425634), PR #87 (89.76%, run 46513501716), and the 2026-11-28 corpus results remain historical; the latest normal gate above supersedes their score, not the historical corpus verification. Preserve [QD](QD-V433-COMPLIANCE.md) historical measurements and [abstract domain algebra](abstract-domain-algebra.md) limitations.

## 4. Update protocol

Every new acceptance record must include domain ID, exact reviewed SHA, PR and run/artifact or reproducible local command, outcome, unresolved limitations, reviewer role and next action. Mark completion only after the relevant criteria pass, merge is confirmed and the exact required checks are verified. Reopen regressions; never relabel diagnostics as certification. The planning branch is the tracking surface; code changes start from main.
