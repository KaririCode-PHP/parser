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

### Evidence update — 2026-12-10

Recorded `main`: `56a5f392649171a13ae435bd19b3129edf25c3c8` (PR #210). Earlier rows above stay historical.

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48505268242](https://github.com/KaririCode-PHP/parser/actions/runs/48505268242) | `4676ef09919021a9969cb2f02d4530113d2ef457` | Full gate after #204 to #207 | Quality passed (21,555 mutants, MSI 93.87 %, strict 93.75 %); runtime guard failed: 3,939.1 runner-seconds. Four runners ran 1.5 to 2.1 times slower than #204's ([ADR-023](../ADR/ADR-023-compiled-code-cache-for-mutation-runs.md)). |
| [48534971930](https://github.com/KaririCode-PHP/parser/actions/runs/48534971930) | `33a1d545f723b56546c40cbc2fb7c36875c512d3` | PR #210, full gate with the compiled-code cache | Passed: 3,061.8 runner-seconds, critical path 481.0 s; 20,021 killed, 1,305 escaped, 52 errors, 8 syntax errors, 24 timeouts, 145 skipped; MSI 93.90 %, strict 93.79 %. |
| [48537340104](https://github.com/KaririCode-PHP/parser/actions/runs/48537340104) | `56a5f392649171a13ae435bd19b3129edf25c3c8` | `main` after #210, full gate | Passed: 3,489.7 runner-seconds, critical path 547.8 s; 20,007 killed, 1,290 escaped, 40 errors, 8 syntax errors, 18 timeouts, 192 skipped; MSI 93.96 %, strict 93.88 %, test kills 92.82 %. Four runners 1.3 to 1.9 times slower than #210's. |
| [48537339932](https://github.com/KaririCode-PHP/parser/actions/runs/48537339932) | `56a5f392649171a13ae435bd19b3129edf25c3c8` | Instruction gate (ADR-021) | Passed: KaririCode over nikic/php-parser 0.674, 0.673 and 0.678 on the nikic, Symfony and own corpora, 2.7 to 3.5 % under the baseline. |

Local, same revision: unit, integration and conformance suites (3,658 tests) pass; `composer security` finds no advisory in either lock and no secret; the four-parser wall-clock competition (PHP 8.4.28, plain, three rounds) puts KaririCode first on all three corpora (ratios 0.774 to 0.886 over the fastest other); the conformance corpus under Zend 8.4.28 (php-src 8.4.28 tests and the 100 pinned packages, 36,642 cases) has one valid source rejected (`stack_limit_013`, the recursion limit) and no crash, as in the [recorded report](conformance-report.md).

Progress on the obligations below, without closing them:

- **P0-MUTATION**: every undecided mutant of `4676ef0`'s gate is classified, one by one, in the [undecided record](mutation-undecided-record-4676ef0.md): 110 never end, 43 are killed by a test after the timeout, 26 do not compile, 9 survivors are now killed, 95 are equivalent with their reason. Open: the 1,290 escaped mutants outside that record, and an independent review of the equivalences.
- **P0-STABILITY**: the missing and extra identities are explained (Infection 0.35.10 keeps `LogicalOr` state across files listed in file-system order); errors, timeouts and skips are classified; the runtime guard passes on the target revision with the compiled-code cache. Open: the strict run on the release revision; the order of tests is not stable between runs (16 to 24 % of kills by another class), which bounds what one run certifies.

### Evidence update — 2026-12-10, afternoon

Recorded `main`: `e750ae33a5f545877cc33ac698753bdfdedd3b6d` (PR #212). Its own full gate did not judge it; the PR's did, on the same tree.

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48541164662](https://github.com/KaririCode-PHP/parser/actions/runs/48541164662) | `b28bb44` (merge ref `134fde7849f84acdb08354c98052bb122ad8a727`) | PR #212, full gate | Passed: 3,289.5 runner-seconds, critical path 532.1 s; 21,555 mutants: 20,023 killed, 1,307 escaped, 51 errors, 8 syntax errors, 22 timeouts, 144 skipped; MSI 93.90 %, strict 93.79 %, kill rate 92.89 % |
| [48544118074](https://github.com/KaririCode-PHP/parser/actions/runs/48544118074) | `e750ae33a5f545877cc33ac698753bdfdedd3b6d` | `main` after #212, full gate | Not judged: shards 0–3 and 8 stopped with `plan provenance mismatch` before any mutant ran. Symfony 8.2.1 was published during the run; the planning job and shards 4–7 and 9 locked `symfony/filesystem` 8.2.1, the other five 8.2.0. `devkit.lock` now pins the toolchain ([record](devkit-migration.md#follow-up-pinned-toolchain)) |
| [48544118093](https://github.com/KaririCode-PHP/parser/actions/runs/48544118093) | `e750ae33a5f545877cc33ac698753bdfdedd3b6d` | Instruction gate (ADR-021) | Passed: 0.674, 0.673 and 0.678 |

Review of #212, local: the cache script's four tests pass, and the new one fails against the previous script (five private directories expected, one found); the scope and runtime-guard tests pass. The change also ends a predictable directory under the shared temporary root, created with the default umask.

The termination sentinels now check what their sources build. By the baseline coverage and class times of run 48541164662, the parser sentinel is the fastest class covering 1,292 killed mutants of `PhpParser`, `NativeTokenStream`, `TokenCursor` and `ExpressionParser`, and the lexer sentinel 543 of `PhpLexer`: 698 seconds of PHPUnit time to a kill. Locally, two workers with OPcache on `e750ae3`'s tree and that run's plan, shards 2, 1 and 5 took 362.7, 395.5 and 452.7 s before the change and 319.3, 293.6 and 457.5 s after it. In shard 1 the lexer sentinel killed 232 mutants instead of 51, and 46 that ended in an error exit are now killed; across the three shards no mutant changed between killed and escaped. The initial run's random order differs between runs, so each shard time carries that noise.

Progress on the obligations below, without closing them:

- **P0-STABILITY**: two runs of one tree now install one toolchain. Which test kills a mutant first still follows the initial run's random order.
- **P0-MUTATION**: the 1,307 escaped mutants of run 48541164662 are not yet classified; the sentinels change when mutants die, not which ones escape.

### Evidence update — 2026-12-10, #213

Recorded `main`: `22c3ea452e76503f73f020a294c4910f20e211c8` (PR #213).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48560233148](https://github.com/KaririCode-PHP/parser/actions/runs/48560233148) | `d776d95` (merge ref `d86a06c0811013eb8fb422c71f0c48806d7c395c`) | PR #213, full gate | Passed: 2,976.0 runner-seconds, critical path 477.8 s; 19,978 killed, 1,313 escaped, 56 errors, 8 syntax errors, 22 timeouts, 178 skipped of 21,555; MSI 93.86 %, strict 93.75 %, kill rate 92.68 % |
| [48563087304](https://github.com/KaririCode-PHP/parser/actions/runs/48563087304) | `22c3ea452e76503f73f020a294c4910f20e211c8` | `main` after #213, full gate | Passed: 3,146.7 runner-seconds, critical path 518.7 s; 20,017 killed, 1,315 escaped, 61 errors, 8 syntax errors, 22 timeouts, 132 skipped of 21,555; MSI 93.86 %, strict 93.76 %, kill rate 92.86 % |
| [48563087015](https://github.com/KaririCode-PHP/parser/actions/runs/48563087015) | `22c3ea452e76503f73f020a294c4910f20e211c8` | Instruction gate (ADR-021) | Passed: 0.674, 0.673 and 0.678 |

Every shard of both runs installed one toolchain: `.kcode/composer.lock` hashes to `6af978e2…`, the bytes of `devkit.lock`.

Mutant by mutant against run 48541164662 (#212), neither run moved a mutant between killed and escaped. The differences are errors, timeouts and skips at the five-second limit. On a runner 1.77 times slower, shard 2 of the PR run skipped 48 mutants that #212's run had killed in about four seconds.

The sentinels killed 740 mutants in the PR run and 806 on `main`, against 290 in run 48541164662. The time this saves is smaller than the spread between runners. Per shard, the same escaped mutants ran between 0.55 and 1.77 times as fast as in run 48541164662. At that run's speeds, the two runs come to about 3,342 and 3,315 runner-seconds, against its 3,289.5. The baseline coverage overstated how often the sentinels come first, because each shard's initial run times the classes again in its own random order. The local shard times before #213 carried the same noise.

Progress on the obligations below, without closing them:

- **P0-STABILITY**: one toolchain per tree. The margin under 3,600 runner-seconds still depends on the runners a run draws: about 8 % at run 48541164662's speeds.
- **P0-MUTATION**: 1,315 escaped mutants on `main`, not yet classified.

### Evidence update — 2026-12-10, #215

Recorded `main`: `484732e130f95164a3aa7bf5a53e7e4294817969` (PR #215).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48615589316](https://github.com/KaririCode-PHP/parser/actions/runs/48615589316) | `7ffe9a4` | PR #215, CI with selective mutation | Passed. The changed lines gave 41 mutants: 40 killed, 1 escaped (`inCompound` in `TypeDeclarationRules`, escaped in run 48563087304 too), removed by `229dd2b` |
| [48619858542](https://github.com/KaririCode-PHP/parser/actions/runs/48619858542) | `85903d3` | PR #215, CI with selective mutation | Passed: 48 mutants on the changed lines, all killed |
| [48620763537](https://github.com/KaririCode-PHP/parser/actions/runs/48620763537) | `484732e130f95164a3aa7bf5a53e7e4294817969` | `main` after #215, CI with selective mutation | Passed: 3,662 tests in the PHP 8.4 gates; 48 mutants on the changed lines, all killed |
| [48620763458](https://github.com/KaririCode-PHP/parser/actions/runs/48620763458) | `484732e130f95164a3aa7bf5a53e7e4294817969` | Instruction gate (ADR-021) | Passed: 0.6742, 0.6731 and 0.6776 |

Wave 1 of the escaped mutants of run 48563087304 ([record](mutation-escaped-record-wave-1.md), [one row per mutant](mutation-escaped-wave-1.csv)) covers the five files with the most, 217 mutants, and one more on a line the wave changed. Of the 218: 76 are killed by five new test classes, 20 removed with dead or redundant code, one by a fix, and 121 equivalent, each with its reason. Per file, Infection at the CI path with the gate's settings, escaped before and after: `CompileTimeLinker` 32 → 13, `PhpTypeChecker` 57 → 40, `StringInterpolation` 37 → 22, `HeapFlowState` 53 → 31, `PhpLexer` 30 → 10 (8 more skipped locally, as before), `TypeDeclarationRules` 30 → 29. Every survivor is a classified equivalent or, in `TypeDeclarationRules`, one of the gate's escaped mutants outside the wave; none is on a changed line.

Two defects the mutants exposed are fixed. A property's set hook typed on one side only is rejected, as Zend 8.4.28 rejects it: php-src's `set_value_parameter_type_variance_001` and `_005` now get its verdict. A cancellation inside a heredoc body reports the body's line and column.

Local, same tree: unit and integration suites (3,662 tests) pass; PHPStan, Psalm, code style and complexity budgets as on `main`. The output of `main` and of the change were compared source by source on the parser corpus, the php-src 8.4.28 tests and the 100 packages (53,264 sources) in seven modes. Only the two variance tests differ. The full gate has not run on this revision (ADR-017: weekly, on tags or on request); it should report about 97 fewer escaped mutants than run 48563087304, less any the new tests kill outside the wave.

Progress on the obligations below, without closing them:

- **P0-MUTATION**: 218 of the 1,315 escaped mutants of run 48563087304 classified. Open: the other 1,097, and an independent review of the 121 equivalences.
- **P0-PHP85**: set hooks typed on one side only are checked. `#[\Override]` on property hooks is still not checked; Zend rejects a hook without a parent method.

### Evidence update — 2026-12-10, #218

Recorded `main`: `149685bbdeae3b31215ecd6f16ab1d666c99e119` (PR #218).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48636490533](https://github.com/KaririCode-PHP/parser/actions/runs/48636490533) | `94796be` | PR #218, CI with selective mutation | Passed: 3 mutants on the changed lines, all killed. On Zend 8.6.0 the ten new PHP 8.6 cases match their fixtures and the parser, and `inheritance-oracle.php check` reports 480 sources, 0 differences; on 8.5.13 the installed Zend matches the fixture's 8.5 column |
| [48637319133](https://github.com/KaririCode-PHP/parser/actions/runs/48637319133) | `149685bbdeae3b31215ecd6f16ab1d666c99e119` | `main` after #218, CI with selective mutation | Passed: 3,740 tests in the PHP 8.4 gates; 3 mutants on the changed lines, all killed |
| [48637319129](https://github.com/KaririCode-PHP/parser/actions/runs/48637319129) | `149685bbdeae3b31215ecd6f16ab1d666c99e119` | Instruction gate (ADR-021) | Passed: 0.6742, 0.6731 and 0.6776, as after #215 |

Wave 2 of the escaped mutants of run 48563087304 ([record](mutation-escaped-record-wave-2.md), [one row per mutant](mutation-escaped-wave-2.csv)) covers the next five files, 149 mutants (`TypeDeclarationRules` has 29 left after wave 1). Of the 149: 105 are killed by four new test classes and new Zend fixtures, 2 removed with dead code, and 42 equivalent, each with its reason; no defect was found. Per file, Infection at the CI path with the gate's settings, escaped before and after: `UserClasses` 31 → 19, `ControlFlowBuilder` 30 → 5, `OverrideConstantRules` 30 → 5, `TypeDeclarationRules` 29 → 3, `PhpHeapTransfer` 29 → 10. Every survivor is a classified equivalent; the five mutants the new coverage generates are killed.

The eleven new linker sources take their 8.4 column from `php -l` of 8.4.28. This host has no 8.5 or 8.6 binary, so their 8.5 and 8.6 columns, and the ten new PHP 8.6 cases, were first confirmed by the PR run above.

Local, same tree: unit and integration suites (3,740 tests) pass; PHPStan, Psalm, code style and complexity budgets as on `main`. The output of `main` and of the change were compared source by source on the parser corpus, the php-src 8.4.28 tests and the 100 packages (53,264 sources) with the semantic passes at 8.4, 8.5 and 8.6: no difference. The full gate has not run on this revision (ADR-017: weekly, on tags or on request); it should report about 107 fewer escaped mutants than run 48563087304 for this wave, besides wave 1's 97, less any the new tests kill outside the waves.

Progress on the obligations below, without closing them:

- **P0-MUTATION**: 367 of the 1,315 escaped mutants of run 48563087304 classified, 218 in wave 1 and 149 in wave 2. Open: the other 948, and an independent review of the 163 equivalences (121 and 42).
- **P0-PHP85**: eleven more linker sources are checked against Zend 8.4, 8.5 and 8.6. `#[\Override]` on a parameter that is not promoted gets a shorter message than Zend's, which adds `(allowed targets: method)`; both reject the source.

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
