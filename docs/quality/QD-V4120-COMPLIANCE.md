# Quality decision record — Specification 4.12.0

**Status: INCOMPLETE — release admission is not established.** Proposed version: 5.2.0. The PHP component declares ARFA 1.3/Core and ASVS 5.0 level 2. The previous release's [QD-V4110-COMPLIANCE](QD-V4110-COMPLIANCE.md) is historical, not admission of this revision.

## Measured revision and scope

- Revision: [`63d8ee2624013f9b7bde1a7f5f75acee3c041a75`](https://github.com/KaririCode-PHP/parser/commit/63d8ee2624013f9b7bde1a7f5f75acee3c041a75)
- Tree: `47c88efa8d6f503019c01a046d0664e13d55e19f`
- Source archive SHA-256: `276409fda56e9133227dce4c466dd75b874fc82ea1667dc8f4e64d0a64565a1f`
- `composer.lock` SHA-256: `d2a32bf73fcf026096cb31a8fe1949daef4fdcfe480d0ecbb9e368c67f95b305`
- `devkit.lock` SHA-256: `41d8d798c869e13632cda8a565769e6cdc8cd01e4f9de8398b0f805947346774`

The Composer lock resolves the published Contract 3.0.0 and Exception 3.1.0; both direct constraints are ^3.0. The `src/` tree is identical to the published 5.1.0 tree (`4d9ef64038ac80be92a77b95d331ab89cb2be245`). No runtime source, workflow, performance baseline, toolchain lock or threshold changes were included in PR #277. The limited dependency transition follows the precedent of the 5.1 release, with no change to the Parser's own public API; consumers retaining Contract 2.x must stay on the previous compatible release.

## Hosted measurements (§29.1)

Measured on 2026-12-31 in [CI 52876203562](https://github.com/KaririCode-PHP/parser/actions/runs/52876203562) and [Performance 52876203526](https://github.com/KaririCode-PHP/parser/actions/runs/52876203526), with the pinned DevKit 1.15.0 PHAR, SHA-256 `27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`.

| Check | Command or evidence | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no errors | no errors | pass |
| Type coverage | `composer psalm` | level 1, no errors | no errors | pass |
| Code style | `composer cs-check` | no files to fix | 0 of 630 | pass |
| Complexity | `composer complexity` | §13 budgets; accepted baseline unchanged | 2,888 methods within budgets, 31 accepted breaches | pass under the pinned 4.11.0 checker |
| Algorithmic cost | `composer perf-audit` | zero unaccepted findings | 333 files, zero findings | pass |
| Unit and integration tests (PHP 8.4) | Gates | no failures | 4,638 tests, 194,590 assertions, 76 skips | pass |
| Lowest dependencies (PHP 8.5) | hosted test suite | no failures | 4,638 tests, 194,591 assertions, 76 skips | pass |
| Coverage | baseline-line-coverage artifact; §19.5 | domain ≥90%, overall ≥80% for lines and branches | line artifact exists; exact percentages and branch proof not verified | incomplete |
| Mutation | 10 shards and consolidation | MSI and covered-code MSI ≥80% | 24,244 mutants; strict MSI and covered MSI 96.539389%; mutation code coverage 100%; 821 escaped; 73 errors, 10 syntax errors, 11 timeouts, 202 skipped | routine distributed pass; reference parity and release certification not established by this run |
| Performance | formal ADR-021 instruction gate (PHP 8.4.29) | <=1% against each baseline | nikic 507,282,735 / 752,070,998 Ir, 0.674514 (-2.76%); Symfony 1,879,569,559 / 2,785,299,443 Ir, 0.674818 (-2.46%); own 1,382,594,085 / 2,051,895,454 Ir, 0.673813 (-4.00%). KaririCode / nikic, OPcache, JIT off | pass |
| Security precheck | project and toolchain Composer audit, secret scan/self-test, fail-closed suite | no advisory or secret; all fail-closed tests pass | both audits clean, zero secret findings, self-test OK, 42 tests / 1,204 assertions | pass as precheck, not G6 |
| Specification | `kcode spec:check` | no failed/incomplete checks | 7 passed, 1 warning for the older toolchain, 0 failed or incomplete | incomplete for current specification review |
| Examples | hosted documentation examples | all executable examples pass | 298 passed, 9 illustrative, 0 failed | pass |
| Supply chain | hosted SBOM artifact | SBOM and promotion evidence | archive checksum verified; CycloneDX 1.5, 115 components, root dev-main, all three project lock packages match; release attestation pending | incomplete |

The 31 complexity exceptions retain their existing reasons in [QD-V4110-COMPLIANCE](QD-V4110-COMPLIANCE.md) and `tools/complexity-baseline.json`. Historical coverage percentages are not asserted as new-revision coverage. The baseline instruction thresholds and mutation thresholds remain unchanged.

## Reproduction and artifacts

- [Formal performance evidence](https://github.com/KaririCode-PHP/parser/actions/runs/52876203526/artifacts/18293242520) — archive SHA-256 `6ab7add0f260149e6a54c5c2de34830b7aacf502b966e225dd555fd88d4bdb50`. Archive checksum and raw steady instruction counts verified; the table reports both implementations and the relative gate result.
- [Mutation consolidation](https://github.com/KaririCode-PHP/parser/actions/runs/52876203562/artifacts/18294010727) — archive SHA-256 `1a01328951b4c340647451046cc8e52ed7003a3573d577b37524141ca96dc0b`.
- [Baseline line coverage](https://github.com/KaririCode-PHP/parser/actions/runs/52876203562/artifacts/18293382216) — archive SHA-256 `fc4b50522d0a45c47e4848b9babc3a133a3ccf64794bba4e029c6e4c058a9bc9`.
- [SBOM](https://github.com/KaririCode-PHP/parser/actions/runs/52876203562/artifacts/18293008698) — archive SHA-256 `3d2424886d9fa6549d40d9bc09e23e1d31301a561c2ad1df2140fb91c700d1d3`.

The performance and SBOM ZIP bytes were independently downloaded and their SHA-256 digests matched GitHub's artifact metadata. The SBOM includes the exact locked Contract, Exception and nikic versions. These are hosted measurements of the revision above, not newly executed measurements of the commit that records them.

## Admission

| Gate | Decision |
| --- | --- |
| G1 | Incomplete: inspect coverage artifact; establish branch coverage and release mutation evidence under the applicable project protocol; review the toolchain warning. |
| G2 | Examples passed. Independent content and docblock review pending. |
| G3 | Independent manual review pending; issue #276 remains open and must be assessed for the intended release, including the resource-boundary concern. |
| G4 | ARFA 1.3 level 1 and ASVS 5.0 level 2 declared in Composer; declaration check passes. |
| G5 | Full §18 review against Specification 4.12.0 pending. |
| G6 | No exact-revision independent receipt verified under §24.7. The release must carry the owner-verified receipt, its promotion note, and the SBOM. |

The release remains blocked until the applicable independent decisions and exact-final-tree evidence are complete. A new tree cannot reuse an earlier G6 receipt. No previous receipt is represented as approval of this revision.
