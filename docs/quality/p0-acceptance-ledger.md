# P0 acceptance ledger

Candidate includes PR #89 and the open-shape algebra correction. This ledger
records scope and acceptance requirements, not a green certification.

| Item | Evidence / remaining condition |
|---|---|
| MSI and covered MSI | Latest confirmed 89.48% (PR #85); both must reach 90% on reviewed revision. |
| Timeout stability | PR #88 bounds workers to two; benchmark same commit, retain normal and strict reports. |
| Equivalent mutants | Require individual diff, reproduction and equivalence justification; no exclusions authorized. |
| Abstract domains | PR #89 PHP 8.5 tests passed; open-key correlation corrected in candidate; composite/widening laws still require review. |
| Grammar target contract | Candidate reports 8.4-8.5; partial 8.5 coverage is explicit. Public metadata change is intentional. |
| Zend conformance | Extend targeted lint fixtures; full corpus differential remains required. |
| AST structure | Candidate adds selected traversal/span/immutability regressions; all-node coverage remains unproven. |
| Merge protection | Repository administrator must require the successful quality, lowest-dependency and dependency-review checks for PRs. |
| Documentation | Record revision-specific evidence and preserve historical baseline. |
| Release | Require full green CI on the exact main commit, strict timeout evidence, independent G3 review and release checklist. |

Do not set QD status PASS based on a merge or functional tests alone. The
independent reviewer and upstream error-code registry release listed in QD
remain distinct external dependencies; do not claim their completion without
evidence.
