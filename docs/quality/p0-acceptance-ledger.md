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

### Evidence update — 2026-12-10, #221

Recorded `main`: `3fcefc7cce755f6c80204c4a06118ff2c337b92a` (PR #221).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48662845130](https://github.com/KaririCode-PHP/parser/actions/runs/48662845130) | `07a8efe` | PR #221, CI | Failed on one linker fixture, `backtick string in a default`: Zend 8.5.13 and 8.6.0 report the error without the backtick's deprecation, which the parser reports while it parses. The row was dropped (`dc77509`) and the divergence recorded |
| [48663554023](https://github.com/KaririCode-PHP/parser/actions/runs/48663554023) | `dc77509` | PR #221, CI with selective mutation | Passed: 3,956 tests in the PHP 8.4 gates and on PHP 8.5; 236 mutants on the changed lines, 233 killed, 3 escaped, all recorded (MSI 98.73 %); on Zend 8.6.0 `inheritance-oracle.php check` reports 507 sources, 0 differences |
| [48665172660](https://github.com/KaririCode-PHP/parser/actions/runs/48665172660) | `3fcefc7cce755f6c80204c4a06118ff2c337b92a` | `main` after #221, CI with selective mutation | Attempt 1: four jobs stopped installing the toolchain (HTTP 504 from `api.github.com`), before any test. Attempt 2 passed: 3,956 tests in the PHP 8.4 gates; 236 mutants on the changed lines, 3 escaped, as on the PR |
| [48665172509](https://github.com/KaririCode-PHP/parser/actions/runs/48665172509) | `3fcefc7cce755f6c80204c4a06118ff2c337b92a` | Instruction gate (ADR-021) | Passed: 0.6742, 0.6731 and 0.6776, as after #218 |

Wave 3 of the escaped mutants of run 48563087304 ([record](mutation-escaped-record-wave-3.md), [one row per mutant](mutation-escaped-wave-3.csv)) covers the next six files, 147 mutants (the last three tie at 23). Of the 147: 95 are killed by new test classes and Zend fixtures, 19 removed with code that never fired, 5 fixed, and 28 equivalent, each with its reason. Per file, Infection at the CI path with the gate's settings, escaped before and after: `Variance` 28 → 7, `LexicalContextBuilder` 26 → 2, `DefaultValue` 24 → 4, `NominalTypeResolver` 23 → 3, `ReceiverMethodExecution` 23 → 9, `PhpArrayValues` 23 → 5. Every survivor is a classified equivalent. The mutants the new coverage generates are killed, except two in `ReceiverMethodExecution` (line 296), equivalent for the reason of line 295.

The mutants exposed divergences from Zend, now fixed. Constant expressions reject what Zend rejects while it compiles (`static::class`, `(expression)::class`, a number as a class, `static::X`, `self`, `parent` and `static` without the scope they need, `instanceof`, backtick strings), with Zend's messages: five php-src 8.4.28 tests the parser accepted (`class_name_as_scalar_error_001` to `_003`, `class_on_expression_in_constant_expression`, `constant_expressions_static_class_name_error`) now get Zend's verdict. Defaults in inheritance messages print as Zend prints them (-2^63, numeric strings, classes named by strings or folded expressions, heredoc and nowdoc values). A set hook typed `callable` follows the target version's rule for a Closure.

Wave 1 recorded two `CastString` mutants of `StringInterpolation` (lines 471 and 474) as equivalent. They were not: a heredoc indented by more than 65,535 characters made the `{0,n}` pattern fail, and its literal parts lost their text. The indentation is now dropped without a pattern; the wave-1 table marks both fixed.

Local, same tree: unit, integration and conformance suites (3,956 tests) pass; PHPStan, Psalm, code style, complexity budgets (2,611 methods, the 38 accepted breaches), documentation checks and the secret scan as on `main`. The output of `main` and of the change were compared source by source on the parser corpus, the php-src 8.4.28 tests and the 100 packages (53,264 sources) with the semantic passes at 8.4, 8.5 and 8.6: only the five php-src tests above differ. The full gate has not run on this revision (ADR-017: weekly, on tags or on request); it should report about 120 fewer escaped mutants than run 48563087304 from this pull request (117 in the six files, 2 in `StringInterpolation`, 1 in `ConstantExpressionRules`), besides the earlier waves', less any the new tests kill outside the waves.

Progress on the obligations below, without closing them:

- **P0-MUTATION**: 514 of the 1,315 escaped mutants of run 48563087304 classified, 218 in wave 1, 149 in wave 2 and 147 in wave 3. Open: the other 801, and an independent review of the 189 equivalences (119 after the correction, 42 and 28) and of the two equivalents the new coverage generated.
- **P0-PHP85**: class references and operations in constant expressions are checked against Zend 8.4, 8.5 and 8.6 (62 sources with Zend 8.4.28's message, 18 more PHP 8.6 lint cases). Still open, recorded in the wave-3 record: dynamic class names in `X::NAME` (`(C)::X`, `$x::X`) that Zend rejects; class parts Zend folds and the printer does not (`(self::Y)::X`); the backtick's deprecation inside a constant expression, which Zend never reports; set-hook variance decided by class types; four hook messages that differ from Zend 8.4.28's.

### Evidence update — 2026-12-10, #224

Recorded `main`: `9d6e4e3c6c8e5fb128bd1dabcb121b00d5adf358` (PR #224).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48691650637](https://github.com/KaririCode-PHP/parser/actions/runs/48691650637) | `2869646` | PR #224, CI with selective mutation | Passed: 3,954 and 4,021 tests in the PHP 8.4 gates, and on PHP 8.5; 199 mutants on the changed lines, all killed; the PHP 8.6 differential passed with the new rows of `write-context-cases.php` and `php86-signature-cases.php` |
| [48692507742](https://github.com/KaririCode-PHP/parser/actions/runs/48692507742) | `9d6e4e3c6c8e5fb128bd1dabcb121b00d5adf358` | `main` after #224, CI with selective mutation | Passed: 3,954 and 4,021 tests in the PHP 8.4 gates; 199 mutants on the changed lines, all killed |
| [48692507713](https://github.com/KaririCode-PHP/parser/actions/runs/48692507713) | `9d6e4e3c6c8e5fb128bd1dabcb121b00d5adf358` | Instruction gate (ADR-021) | Passed: 0.6744, 0.6733 and 0.6777 (0.6742, 0.6731 and 0.6776 after #221) |

Wave 4 of the escaped mutants of run 48563087304 ([record](mutation-escaped-record-wave-4.md), [one row per mutant](mutation-escaped-wave-4.csv)) covers the next six files, 119 mutants. Of the 119: 58 are killed by new test classes and Zend fixtures, 10 removed with code no input can observe, 9 fixed, and 42 equivalent, each with its reason. Per file, Infection at the CI path with the gate's settings, escaped before and after: `PrettyPrinter` 20 → 0, `PartialMethodSignatures` 21 → 1, `PhpSequentialArrayLiteral` 20 → 9, `ArraySnapshot` 19 → 10, `ExpressionParser` 18 → 9, `PhpParser` 9 → 8. The counts before are local: this host neither generates nor runs twelve of the gate's mutants, which were checked by their hunks instead. Every survivor is a classified equivalent, two of them generated by the new coverage in `PhpSequentialArrayLiteral` (lines 70 and 135).

The mutants exposed divergences from Zend, now fixed. `++$x ** 2`, `--$x->y ** 2` and `$a = &$b ** 2` parse as `(++$x) ** 2` and `($a = &$b) ** 2`; the parser rejected them. Attributes before an operand other than a closure or an arrow function are a syntax error, and an attributed statement gives its groups to the closure. `new A(...)`, `new class(...) {}` and an attribute argument `(...)` get Zend's compile errors. The warning on a partial application names its target as declared. The printer's strict mode refuses an operator it has no symbol for. Five php-src 8.4.28 tests the parser accepted now get Zend's verdict (`first_class_callable_008`, `_011`, `_assert2`, `_assert3`, `019_variable_attribute_name`), and so do four attribute snippets of the parser corpus.

Local, same tree: unit, integration and conformance suites (4,021 tests) pass; PHPStan, Psalm, code style, complexity budgets (2,617 methods, the 38 accepted breaches), documentation checks and the secret scan as on `main`. The output of `main` and of the change were compared source by source on the parser corpus, the php-src 8.4.28 tests and the 100 packages (53,264 sources): parsed alone, with the semantic passes at 8.4, 8.5 and 8.6, lexed and printed. Only the sources above differ, plus five corpus sources at 8.6 whose partial-application warnings now name the target as declared. The full gate has not run on this revision (ADR-017: weekly, on tags or on request). It should report about 82 fewer escaped mutants than run 48563087304 from this pull request (77 in the six files, 5 in `PartialSignatureRules`), besides the earlier waves', less any the new tests kill outside the waves.

Progress on the obligations below, without closing them:

- **P0-MUTATION**: 633 of the 1,315 escaped mutants of run 48563087304 classified, 218 in wave 1, 149 in wave 2, 147 in wave 3 and 119 in wave 4. Open: the other 682, an independent review of the 231 equivalences (119 after wave 3's correction, 42, 28 and 42), and of the four equivalents the new coverage generated (two in wave 3, two in wave 4).
- **P0-PHP85**: the fixes above are checked against Zend 8.4, 8.5 and 8.6: shapes from nikic/php-parser, rows in `write-context-cases.php`, `php86-signature-cases.php`, `InvalidSyntaxTest` and `ConformanceCorpusRegressionTest`. The wave found dereferences the parser accepts and Zend's grammar does not allow (its record, section 6); #225 fixes them (next section).

### Evidence update — 2026-12-11, #225

Recorded `main`: `ed3f1b733c923326d5297a56e74226585f7a656d` (PR #225).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48704484291](https://github.com/KaririCode-PHP/parser/actions/runs/48704484291) | `50f0c92` | PR #225, CI with selective mutation | Passed: 3,985 and 4,052 tests in the PHP 8.4 gates, 4,052 on PHP 8.5; 112 mutants on the changed lines, all killed. Zend 8.5.13 compiles what the fixture's 8.5 column records; on Zend 8.6.0 `php86-conformance.php` checks its 381 rows with the other cases, 0 mismatches |
| [48705204800](https://github.com/KaririCode-PHP/parser/actions/runs/48705204800) | `ed3f1b733c923326d5297a56e74226585f7a656d` | `main` after #225, CI with selective mutation | Passed: 3,985 and 4,052 tests in the PHP 8.4 gates; 112 mutants on the changed lines, all killed |
| [48705204860](https://github.com/KaririCode-PHP/parser/actions/runs/48705204860) | `ed3f1b733c923326d5297a56e74226585f7a656d` | Instruction gate (ADR-021) | Passed: 0.6746, 0.6737 and 0.6776 (0.6744, 0.6733 and 0.6777 after #224) |

#225 fixes the defect wave 4 found ([ADR-001 amendment](../ADR/ADR-001-pratt-tdop-expression-engine.md#amendment--operands-of-prefix-variables-and-dereferences-2026-12-10)). A call, a subscript, `->`, `?->` or `::` after an operand Zend's grammar does not dereference is a syntax error: a closure, a `match`, `isset()`, `empty()`, `exit()`, `eval()`, a number, a heredoc, a nowdoc, backticks, a postfix `++` or `--`, `exit(...)`, a magic constant called or before `::`, `static` before anything but `::`. `::` after a class Zend folds into a value that is no string is Zend's compile error "Illegal class name": a number in parentheses, and before a member other than `class` an array of literals or `true`, `false`, `null` or `__LINE__` in parentheses. `tests/Fixtures/dereference-cases.php` holds Zend 8.4.28's verdicts on 381 sources: a matrix of 322 operands and operators, and 59 more rows (arrays, `::class`, `exit(...)`, postfix `--`, binary heredocs, `static` in capitals, decided operands). Four php-src 8.4.28 tests the parser accepted now get Zend's verdict (`bug69805`, `bug77530`, `invalid_const_class_name`, `oss_fuzz_59764`), and so does one corpus source (`0::x`). No package differs, and nothing printed differs. At its next run the conformance report's group "Illegal class name" (four php-src tests per target) should keep only `bug70782`; the report is unchanged until then.

The first commit checked in the operator loop. The pre-push instruction gate measured +0.74 %, +1.02 % and +1.24 % against wave 4's push, and the second commit moved the check to the first operator on the operands no fast path of the loop builds: +0.027 %, +0.070 % and −0.072 %, within the spread between runs of one tree. The budgeted route reads no token more. Infection on `ExpressionParser.php`: 1,027 mutants, 13 escaped. Nine are wave 4's equivalents; the other four, in `literalBase()`'s arm for `true`, `false` and `null`, are killed by a test the change adds. Locally that leaves none of the 110 mutants on the changed lines escaped; CI's selective lane killed all 112 it generated on them.

Progress on the obligations below, without closing them:

- **P0-PHP85**: dereferences are checked against Zend 8.4, 8.5 and 8.6 (381 sources). Still open, recorded in the ADR amendment: "Illegal class name" that only Zend's constant folding finds (`(1 + 2)::C`, php-src `bug70782`'s `(-0)::$prop`, `[-1]::C`, `(PHP_INT_MAX)::C`); `::class` on a value Zend folds outside constant expressions ("Cannot use "::class" on array", on `true` and the like); and `[]::{A}` in a constant expression, which gets "Illegal class name" where Zend says "Class name must be a valid object or a string", both rejecting it.

### Evidence update — 2026-12-11, #228

Recorded `main`: `251928203fb08f339c2da92ed19b823a04ec6efa` (PR #228).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48762240528](https://github.com/KaririCode-PHP/parser/actions/runs/48762240528) | `2f58dc4` | PR #228, CI with selective mutation | Passed: 4,012 and 4,079 tests in the PHP 8.4 gates, 4,079 on PHP 8.5, which lints the 8.5 column of `inheritance-cases.php`; 54 mutants on the changed lines, all killed; the PHP 8.6 differential passed, 0 mismatches |
| [48763424060](https://github.com/KaririCode-PHP/parser/actions/runs/48763424060) | `251928203fb08f339c2da92ed19b823a04ec6efa` | `main` after #228, CI with selective mutation | Passed: 4,012 and 4,079 tests in the PHP 8.4 gates; 54 mutants on the changed lines, all killed |
| [48763423590](https://github.com/KaririCode-PHP/parser/actions/runs/48763423590) | `251928203fb08f339c2da92ed19b823a04ec6efa` | Instruction gate (ADR-021) | Passed: 0.6746, 0.6737 and 0.6776 (the same after #225) |

Wave 5 of the escaped mutants of run 48563087304 ([record](mutation-escaped-record-wave-5.md), [one row per mutant](mutation-escaped-wave-5.csv)) covers the next six files, 102 mutants, and three more on lines the wave changed in `MethodLookup` and `ReceiverConstructorEffects`. Of the 105: 85 are killed by new test classes and Zend fixtures, 13 removed with code no input can observe, and 7 equivalent, each with its reason. Three of them, mutants of a flag the wave removed from `MethodLookup::select()`, were run on `main`'s code, where a static call took the lexical private method; the new test kills them there. Per file, Infection at the CI path with the gate's settings, escaped before and after: `MethodDispatchResolver` 18 → 0, `ReceiverFlowIndex` 18 → 0, `ControlFlowRules` 17 → 1, `NoDiscardFlowRules` 16 → 3, `Inheritance` 15 → 3, `DeclaredPropertyResolver` 16 → 1, `MethodLookup` 10 → 8, `ReceiverConstructorEffects` 4 → 3. Every survivor of the six files is a classified equivalent, one of them generated by the new coverage (`NoDiscardFlowRules.php` 154); the eleven of the other two stay open.

The wave fixed one divergence from Zend: `void` and `never` outside a standalone type are reported in Zend's words ("Void can only be used as a standalone type", "never can only be used as a standalone type"), which three php-src 8.4.28 tests expect (`nullable_void`, `union_types/void_with_class`, `union_types/never_with_class`).

Local, same tree: unit, integration and conformance suites (4,079 tests) pass; PHPStan, Psalm, code style, complexity budgets (2,622 methods, the 38 accepted breaches), documentation checks and the secret scan as on `main`. The output of `main` and of the change were compared source by source on the parser corpus, the php-src 8.4.28 tests and the 100 packages (53,264 sources): parsed alone, with the semantic passes at 8.4, 8.5 and 8.6, and printed. Only eight sources differ, at each version and all by the message above: the three php-src tests and five corpus sources. The full gate has not run on this revision (ADR-017: weekly, on tags or on request). It should report about 97 fewer escaped mutants than run 48563087304 from this pull request (94 in the six files, 3 in `MethodLookup` and `ReceiverConstructorEffects`), besides the earlier waves', less any the new tests kill outside the waves.

Progress on the obligations below, without closing them:

- **P0-MUTATION**: 738 of the 1,315 escaped mutants of run 48563087304 classified, 218 in wave 1, 149 in wave 2, 147 in wave 3, 119 in wave 4 and 105 in wave 5. Open: the other 577, an independent review of the 238 equivalences (119 after wave 3's correction, 42, 28, 42 and 7), and of the five equivalents the new coverage generated (two in wave 3, two in wave 4, one in wave 5).
- **P0-PHP85**: the message above is checked against Zend 8.4, 8.5 and 8.6. The wave met `#[\Override]` on property hooks again, open since #215; #229 fixes it (next section).

### Evidence update — 2026-12-11, #229

Recorded `main`: `46e7f37510c5201e4d63dd6ce1dc2fcf814ce73a` (PR #229).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48766547243](https://github.com/KaririCode-PHP/parser/actions/runs/48766547243) | `1f6a49f` | PR #229, CI with selective mutation | Passed: 4,015 and 4,082 tests in the PHP 8.4 gates, 4,082 on PHP 8.5, which lints the 8.5 column of `inheritance-cases.php`; 109 mutants on the changed lines, 107 killed, 2 equivalent (below); on Zend 8.6.0 `inheritance-oracle.php check` found 0 mismatches |
| [48767766164](https://github.com/KaririCode-PHP/parser/actions/runs/48767766164) | `46e7f37510c5201e4d63dd6ce1dc2fcf814ce73a` | `main` after #229, CI with selective mutation | Passed: 4,015 and 4,082 tests in the PHP 8.4 gates; 109 mutants on the changed lines, 107 killed, the same 2 equivalents |
| [48767766139](https://github.com/KaririCode-PHP/parser/actions/runs/48767766139) | `46e7f37510c5201e4d63dd6ce1dc2fcf814ce73a` | Instruction gate (ADR-021) | Passed: 0.6746, 0.6737 and 0.6776 (the same after #228) |

#229 checks `#[\Override]` on property hooks as Zend does ([ADR-018 amendment](../ADR/ADR-018-compile-time-class-linking.md#amendment--override-on-property-hooks-2026-12-11)), the P0-PHP85 item open since #215. A hook overrides when the parent's property, not private, has the hook's operation: a hook of its kind, or on a backed property get, and set unless readonly. Zend checks the methods first, then each property in declaration order: its own `#[\Override]` (8.5), then its get hook, then its set hook. 22 sources with Zend's verdicts at 8.4, 8.5 and 8.6 join `inheritance-cases.php`. php-src 8.4.28's `property_hooks/override_attribute_fail`, which the parser accepted, is rejected with Zend's message at each version; no package or corpus source differs, with the semantic passes at 8.4, 8.5 and 8.6. The pre-push instruction gate measured 0.6743, 0.6741 and 0.6770, as on #228's push.

Infection on the four files the change touches, against `main`: `Inheritance` 3 → 4 escaped, `PropertyDeclarations` 14 → 15, `UserClasses` 19 → 19, `ClassShape` 2 → 2. The two new survivors are equivalent. `PropertyDeclarations.php` 121 (`Identical`, get and set swapped in `hasOperation()`): the two operations differ only for a readonly parent, and no hooked property overrides one ("Cannot redeclare readonly property … as non-readonly", "Hooked properties cannot be readonly"). `Inheritance.php` 220 (`Continue_` to `break`): a class's own properties come first in its table, so after the first inherited one only inherited ones follow. Two mutants of the promoted-property notes survived the first commit and are killed by two rows the change adds.

Progress on the obligations below, without closing them:

- **P0-PHP85**: `#[\Override]` on property hooks is checked against Zend 8.4, 8.5 and 8.6. Still open among the hook checks: four messages that differ from Zend 8.4.28's while both reject the source ("Hooked properties cannot be readonly", "Non-abstract property hook must have a body", the by-reference get beside a set, the set parameter's type; the last two name the class, which the type checker does not carry), and set-hook variance decided by class types.
- **P0-MUTATION**: the two equivalents above join the review of the equivalences.

### Evidence update — 2026-12-11, #233 and the 4.15.0 candidate

Recorded `main`: `e3fa6e1ec14956ddd04f81db37ff72388254216c` (PR #234, the 4.15.0 cut), the release candidate. `main` has since moved to `f9fc3e1` (#232, documentation, listed under Unreleased).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48777737033](https://github.com/KaririCode-PHP/parser/actions/runs/48777737033) | `014b910` | PR #233, CI with selective mutation | Passed: 4,030 and 4,097 tests in the PHP 8.4 gates, 4,097 on PHP 8.5, which lints the 8.5 column of `inheritance-cases.php`; 172 mutants on the changed lines, 165 killed, 3 errors, 4 equivalent (below); on Zend 8.6.0 `inheritance-oracle.php check` found 0 differences in 572 sources |
| [48778418153](https://github.com/KaririCode-PHP/parser/actions/runs/48778418153) | `04013d4` | `main` after #233, CI with selective mutation | Passed: the same 172 mutants and 4 equivalents; 0 differences in 572 sources on Zend 8.6.0 |
| [48778418247](https://github.com/KaririCode-PHP/parser/actions/runs/48778418247) | `04013d4` | Instruction gate (ADR-021) | Passed: 0.6746, 0.6737 and 0.6776 (the same after #229) |
| [48778892555](https://github.com/KaririCode-PHP/parser/actions/runs/48778892555) | `8587aa4` | PR #234, CI, documentation route | Passed |
| [48779173031](https://github.com/KaririCode-PHP/parser/actions/runs/48779173031) | `e3fa6e1` | Release candidate readiness (dispatch) | Passed: stable API against an installed v4.14.0, 146 types before and after, nothing to review (27 additions: the `DiagnosticCode` constants 9821–9829); the exported archive installed without dev dependencies and its smoke test passed on Linux PHP 8.4.28, 8.5.13 and 8.6.0, Windows 8.4.28 and macOS 8.4.28 |
| [48782728193](https://github.com/KaririCode-PHP/parser/actions/runs/48782728193) | `e3fa6e1` | CI with the full ten-shard mutation gate (dispatch on `release-candidate/4.15.0`) | Passed: 21,825 mutants, 20,740 killed, 790 escaped, 50 errors, 8 syntax errors, 17 timeouts, 220 skipped on time, 0 uncovered or ignored; MSI 96.34 % (covered 96.34 %, strict 96.26 %), mutation coverage 100 %, test kill rate 95.03 %; critical path 470 s, 3,479 worker-seconds |
| [48779574988](https://github.com/KaririCode-PHP/parser/actions/runs/48779574988) | `e3fa6e1` | Performance (dispatch): instruction gate and competition | Passed: 0.6746, 0.6737 and 0.6776; the competition below |
| [48779578626](https://github.com/KaririCode-PHP/parser/actions/runs/48779578626) | `e3fa6e1` | Conformance corpus (dispatch), the parser alone | Passed. php-src agreement 26,489 (97.63 %), 26,493 (97.64 %) and 26,501 (97.67 %) for Php84, Php85 and Php86 (26,480, 26,484 and 26,492 at `b9ca750`); invalid sources accepted 643, 639 and 631 (652, 648 and 640); valid sources rejected 1, crashes 0; deprecations same / missing / extra 72 / 2 / 0, 245 / 2 / 0 and 351 / 4 / 0; packages 15,807 of 15,808 for every target |

Competition of run 48779574988, fastest samples, KaririCode's time over the fastest other parser's (below 1: KaririCode first):

| PHP | Mode | own | nikic | symfony |
|---|---|---:|---:|---:|
| 8.4 | plain | 0.903 | 0.932 | 0.864 |
| 8.4 | opcache | 0.872 | 0.916 | 0.833 |
| 8.4 | jit | 1.103 | 1.076 | 1.056 |
| 8.5 | plain | 0.915 | 0.961 | 0.870 |
| 8.5 | opcache | 0.882 | 0.935 | 0.840 |
| 8.5 | jit | 1.038 | 0.998 | 0.994 |
| 8.6 | plain | 0.897 | 0.943 | 0.847 |
| 8.6 | opcache | 0.805 | 0.829 | 0.779 |
| 8.6 | jit | 1.003 | 0.978 | 0.959 |

KaririCode is first in the 18 cells without JIT and in 4 of the 9 with the tracing JIT (22 of 27; 23 in the [official post-197 snapshot](../benchmarks/jit-engineering-closure/OFFICIAL-CI.md), where PHP 8.6 JIT on `own` was 0.992). The instruction counts the gate measures did not change, and the JIT cells near 1 are within the hosted runners' variation; the competition is not a gate.

#233 reports the property-hook errors as Zend does ([ADR-018 amendment](../ADR/ADR-018-compile-time-class-linking.md#amendment--zends-hook-messages-and-anonymous-class-names-2026-12-11)), the four messages #229 left open:
- Zend's words for the readonly, missing-body, set-parameter and by-reference errors.
- The by-reference get beside a set is checked where `zend_verify_hooked_property()` checks it, as the class is linked, and keeps code 9810. A class whose parent is declared elsewhere is no longer rejected while the file compiles. A `&get` inherited beside an own `set` is rejected, as is one beside a `set` on a property that redeclares a backed one.
- A hook of a static property, and a final hook of a private one, get Zend's first error before the missing body.
- Anonymous classes are named as `zend_generate_anon_class_name()` names them.

Fixtures and corpora:
- 37 sources join `inheritance-cases.php` (111 verdicts), each checked against Zend 8.4.28 locally and 8.6.0 in CI.
- php-src 8.4.28's `get_by_ref_backed`, which the parser accepted, is rejected with Zend's message. `invalid_static_prop`, `invalid_final_private` and `private_prop_final_hook` get Zend's first error, and `readonly` and `set_value_parameter_type_variance_001`, `_002` and `_005` its message.
- With the semantic passes at 8.4, 8.5 and 8.6, the change differs from `main` on 9 php-src sources (those above) and on 7 sources of the parser corpus, which carry the old messages. No package differs.

Infection on the seven files the change touches, against `main`, with the same configuration and one file at a time:

| File | Escaped on `main` → on the change |
|---|---|
| `PropertyDeclarations` | 15 → 14 |
| `UserClasses` | 19 → 19 |
| `Inheritance` | 4 → 4 |
| `CompileTimeLinker` | 9 → 10 |
| `Declaration` | 0 → 0 |
| `MemberShape` | 6 → 6 |
| `PhpTypeChecker` | 27 → 40 |

`main`'s run skipped 14 mutants of `PhpTypeChecker` because every test that covers them took longer than the five-second timeout; the change's run skipped none. The 13 more survivors of `PhpTypeChecker` and the one more of `CompileTimeLinker` are wave-1 equivalents.

Two survivors of run 48563087304 are killed by the cases the change adds: `PropertyDeclarations.php` 111, `IncrementInteger` and `Assignment` in `inherit()`.

Equivalent:
- `PropertyDeclarations.php` 241 and 242 (`IncrementInteger`, `: 0` → `: 1`) set bit 1, `MethodShape::STATIC`, in the flags `flags()` builds for `hooked()`. `hooked()` is the only reader of those flags and never reads that bit. 241 is 210 in run 48563087304, and the same holds for 236's two mutants (205 there).
- `UserClasses.php` 91 (`Increment`, `ConcatOperandRemoval`): the counter only keeps anonymous names apart, and an anonymous class is never registered. These are wave 2's rows 43 and 44, on the code `anonymousName()` now holds.

Local checks before the push:
- Unit, integration and conformance suites: 4,097 tests pass.
- PHPStan, Psalm and code style pass. Complexity: 2,632 methods, with the 38 accepted breaches.
- The pre-push instruction gate measured 0.6743, 0.6741 and 0.6770, as on #229.

The 4.15.0 candidate:
- #234 cut the changelog (the pull requests merged from #186 to #234), listed 4.15 as supported and added UPGRADING's section from 4.14.
- The stable-API comparison, the consumer installs, the full gate, the performance workflow and the conformance corpus ran on `e3fa6e1` itself, by dispatch.
- A first full gate on `main` (run [48779571103](https://github.com/KaririCode-PHP/parser/actions/runs/48779571103)) was cancelled when #232 reached `main`, by the workflow's concurrency group. Its re-run of the cancelled shard stopped at the orchestrator's provenance check: "plan provenance mismatch", because a plan belongs to its attempt. The gate then ran on `release-candidate/4.15.0`, which points at `e3fa6e1`; the readiness run that this push started was cancelled as a duplicate.
- The GitHub release and its tag `v4.15.0` are left to the maintainer, because this session's GitHub access refuses both (HTTP 403). The tag will run CI and the performance workflow again, and publication runs the conformance report.
- This candidate is not the P0 certification.

Progress on the obligations below, without closing them:

- **P0-MUTATION**: of the 577 open mutants of run 48563087304, 2 are killed and 3 classified equivalent by #233 (above); 572 stay open. The three new equivalents (#233's `PropertyDeclarations.php` 242 and `UserClasses.php` 91) join the review. The full gate on `e3fa6e1` leaves 790 escaped of 21,825 (1,315 of 21,555 in run 48563087304).
- **P0-PHP85**: the property-hook messages and the order of their checks are checked against Zend 8.4, 8.5 and 8.6. Still open among the hook checks:
  - set-hook variance decided by class types;
  - an error the type checker reports in a member declared after the property comes before the hook's (`CompileTimeLinker::failed()`);
  - `public get` in a hook is a syntax error, where Zend reports "Cannot use the public modifier on a property hook" (php-src `invalid_hook_visibility`).
- **P0-RELEASE**: the evidence of the 4.15.0 candidate is above. The conformance figures of `conformance.md` are still those of `b9ca750`: refreshing its semantic column needs the semantic runs under Zend 8.5 and 8.6, which the conformance workflow does not make.

### Evidence update — 2026-12-11, #237

Recorded `main`: `a0c5932603897a8f3b567abab9e8c7d90cebfbbb` (PR #237).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48807948817](https://github.com/KaririCode-PHP/parser/actions/runs/48807948817) | `9bf2896` | PR #237, CI with selective mutation | Passed: 4,162 tests on PHP 8.5, which lints the 8.5 column of `inheritance-cases.php` and the first errors `PropertyHookOrderTest` records; 562 mutants on the changed lines, 551 killed, 1 timed out, 2 syntax errors, 7 equivalent (below), MSI 98.75 % (strict 98.57 %); on Zend 8.6.0 `inheritance-oracle.php check` found 0 differences in 663 sources |
| [48809846378](https://github.com/KaririCode-PHP/parser/actions/runs/48809846378) | `a0c5932` | `main` after #237, CI with selective mutation | Passed: the same 562 mutants and 7 equivalents; 0 differences in 663 sources on Zend 8.6.0 |
| [48809846368](https://github.com/KaririCode-PHP/parser/actions/runs/48809846368) | `a0c5932` | Instruction gate (ADR-021) | Passed: 0.6745, 0.6736 and 0.6776 (0.674515, 0.673613 and 0.677561; 0.674627, 0.673723 and 0.677608 after #236) |

#237 checks property hooks as Zend 8.4, 8.5 and 8.6 check them, with Zend's messages and in Zend's order ([ADR-018 amendment](../ADR/ADR-018-compile-time-class-linking.md#amendment--the-hook-checks-in-zends-order-2026-12-11), SPEC-002 §4.6 to §4.8), the three hook items #233 left open:
- A modifier on a hook other than `final`, or `final` twice, is the error Zend raises as it parses ("Cannot use the public modifier on a property hook", "Multiple final modifiers are not allowed"), code 9633, before any error of the compiler.
- A set parameter typed by classes is decided by the linker with the classes declared before its class, as `zend_verify_property_hook_variance()` does; a class it cannot decide waits for run time and is not linked early.
- The checks of a property and its hooks run in the walk in Zend's order (`PropertyDeclarationRules`), and the linker inserts its error where Zend reaches it (`DiagnosticBag::insert()`), or not at all after an earlier error of the class: `CompileTimeLinker::failed()` is gone.

The same function's other divergences went with them: hook names other than get and set, empty lists, a parameter list on get, a set hook without exactly one plain parameter and a hook twice are rejected with Zend's messages (code 9830); `GET` and `Set` are hooks; a hook list promotes a parameter, with or without a modifier; a hook list after the second property of a declaration is a syntax error. Without the semantic passes the parser still rejects the unknown names and the empty lists, with Zend's messages; they ride on the tree with the deprecations, at no cost to sources without them.

Fixtures and corpora:
- 91 sources join `inheritance-cases.php` (273 verdicts), checked against Zend 8.4.28 locally, 8.5 and 8.6.0 in CI; `PropertyHookOrderTest` records the first error of 27 sources Zend could report several errors for, linted against the installed Zend.
- php-src 8.4.28, with the semantic passes at 8.4, 8.5 and 8.6: `bug004`, `duplicate_hook`, `no_get_parameters`, `set_by_ref` and `set_variadic`, which the parser accepted, are rejected with Zend's message; `invalid_empty_hooks`, `invalid_hook_visibility`, `invalid_static`, `unknown_hook` and `unknown_hook_private` get Zend's message; `readonly` reports Zend's first error alone. No package differs from `main` in any mode; the parser corpus differs on 14 sources, which carry the old messages or a first error that now is Zend's.

Infection on the lines changed since `main`, with the gate's settings: the first local run left 61 survivors. Tests and fixture rows killed most of them; code no input could observe went (`acceptsAll()`'s unreachable branches, a filter of promoted parameters, a list where Zend reaches one set hook, a reset never read, a copied visibility mapping, the `: 0` alternatives of the hook flags). That also removes the two equivalents #233 classified in `PropertyDeclarations::flags()` (lines 241 and 242): the flags of a hook now come from a table. The seven survivors are equivalent:
- `PhpTypeChecker.php` 461 and 488 (`DecrementInteger`, `$features = 0` → `-1`): the feature bits only decide which passes run after the walk; with every bit set, they run and find nothing more.
- `PhpTypeChecker.php` 463 (`DecrementInteger`, `IncrementInteger`, `Plus` on `$depth + 1`): the walk's depth only decides whether a `declare` is nested (`> 1`); the children of a property are at depth 3 or more.
- `PhpTypeChecker.php` 467 (`Assignment`, `|=` → `=` over a property's type and default): a type sets no feature bit.
- `CompileTimeLinker.php` 216 (`LessThan`, `<` → `<=`): on a tie between the linker's offset and an earlier error of the type checker, that error stays first either way.

Instruction counts, `main` (`fa5da82`) and the change measured in one worktree path, after OPcache's two-second update protection: nikic −226,509 and Symfony −240,514 instructions per pass; own +593,905, the same in two repeats and with the cycle collector off. Per parse, an empty file costs 27 instructions less and a class of 200 properties and 400 parameters 128,032 less (−0.18 %); the own corpus by directory, each in one process, costs less in Semantic, Parser and the rest, +19,513 in AST. CI's gate, on its runner, measured all three corpora lower.

Local checks before the push: 4,162 tests pass; PHPStan, Psalm and code style pass; complexity 2,659 methods with 37 accepted breaches (38 before: the moved `acceptsAll()` fits the budget); ArfaConformance passes; the pre-push gate measured 0.6743, 0.6736 and 0.6773.

Progress on the obligations below, without closing them:

- **P0-PHP85**: the property-hook checks of `zend_compile_property_hooks()`, `zend_verify_property_hook_variance()` and the hook modifiers are checked against Zend 8.4, 8.5 and 8.6; no hook item of #233's list is left. Found on the way and still open:
  - repeated member modifiers (`public private $p`, `static static function`, `final final function`, `readonly readonly`) are accepted, where Zend reports "Multiple access type modifiers are not allowed" and the like;
  - `new` and `match` in a property's default value are accepted, where Zend reports "New expressions are not supported in this context" and "Constant expression contains invalid operations";
  - messages without the class Zend names: "Private constant X cannot be final …", "Property $p cannot have type void", "Property $p cannot have type callable" (Zend: `C::X`, `C::$p`);
  - a by-reference set hook (`&set`): Zend deprecates "Returning by reference from a void function", which the parser does not report;
  - without the semantic passes, an anonymous class is named `class@anonymous` in the new hook messages.
- **P0-MUTATION**: the seven equivalents above join the review; #233's two equivalents in `flags()` are gone with the code. Of the 577 open mutants of run 48563087304, 572 stay open.

### Evidence update — 2026-12-11, release v4.15.0

Recorded release: [`v4.15.0`](https://github.com/KaririCode-PHP/parser/releases/tag/v4.15.0), published on 2026-12-11 at 15:33:57 UTC on `e3fa6e1ec14956ddd04f81db37ff72388254216c`, the candidate of the section above. It was published in the maintainer's signed-in browser, at his request, because this session's GitHub access refuses releases and tags (HTTP 403); the release created the tag, a lightweight tag on `e3fa6e1`. Its notes are the changelog's 4.15.0 section, with links to the files at `v4.15.0`; the text GitHub stores is the prepared text once its line endings are normalized (SHA-256 `4f72ced95a29e73f0adc604c35d62bec17f9f77204a97bf188b172272f46cbd4`).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48814986493](https://github.com/KaririCode-PHP/parser/actions/runs/48814986493) | `e3fa6e1` | CI on the tag, with the full ten-shard mutation gate | Passed: 21,829 mutants, 20,789 killed, 785 escaped, 59 errors, 8 syntax errors, 24 timeouts, 164 skipped on time, 0 uncovered or ignored; MSI 96.38 % (covered 96.38 %, strict 96.27 %), mutation coverage 100 %, test kill rate 95.24 %; critical path 552 s, 3,494 worker-seconds |
| [48814986466](https://github.com/KaririCode-PHP/parser/actions/runs/48814986466) | `e3fa6e1` | Performance on the tag: instruction gate and competition | Passed: 0.6746, 0.6737 and 0.6776 (−2.74 %, −2.62 % and −3.46 % against the baseline), as in run 48779574988; the nine competition jobs passed |
| [48814986465](https://github.com/KaririCode-PHP/parser/actions/runs/48814986465) | `e3fa6e1` | Conformance corpus on publication, the parser alone | Passed; the release carries its `conformance-report.md` (19,018 bytes), with the figures of run 48779578626: php-src agreement 97.63, 97.64 and 97.67 % for Php84, Php85 and Php86, packages 15,807 of 15,808 for every target, 0 crashes |

The full gate ran twice on `e3fa6e1`: run 48782728193 on the candidate branch, run 48814986493 on the tag. Their shard reports, matched mutant by mutant (file, line, mutator and diff):
- 21,579 mutants have the same verdict, and none moved between killed and escaped.
- 11 moved between killed and errored, a detection either way: the errored ones stop in the middle of PHPUnit's output, where in the other run a test fails first. Infection's test order is not stable (#209).
- 90 have a verdict in one gate only. The other gate skipped them on time (220 skipped on the candidate, 164 on the tag), or they are `LogicalOr` mutants only one gate made: the tag made four more, two in shard 4 and two in shard 5, with the same files in the same shards. #209 found why: Infection lists the files in the file system's order, and `LogicalOr` keeps state across them.
- The escaped mutants differ only there. One escaped on the tag only (`TokenCursor.php` 555, `GreaterThan`) and six on the candidate only (`PhpParser.php` 567 and 569, `ExpressionParser.php` 2080 three times, `ControlFlowBuilder.php` 402); each was skipped on time in the other gate.

Branches: `release-candidate/4.15.0`, on `e3fa6e1`, was deleted in the same browser session after the release; its commit is in `main` and tagged. `fix/hook-rules` and `docs/ledger-hook-rules` were already gone after #237 and #238 merged. Left: `main`, the planning branch and the `validation/*` evidence branches.

Progress on the obligations below, without closing them:

- **P0-RELEASE**: 4.15.0 is published on the revision whose evidence the section above records, and Packagist serves it: `composer require kariricode/parser:^4.15` resolves `v4.15.0` (the package has been on Packagist since 2026-12-07). It is not the P0 certification: the certification itself, required checks, an independent G3 review and the upstream code registry stay open.
- **P0-STABILITY**: the two full gates of `e3fa6e1` are reconciled mutant by mutant above. No verdict moved between killed and escaped; the differences come from time skips, Infection's test order and the state `LogicalOr` keeps (#209).

### Evidence update — 2026-12-11, #241

Recorded `main`: `51dff177be5d8fbe0fab17cb0cc1cf4fe4708737` (PR #241).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48846978442](https://github.com/KaririCode-PHP/parser/actions/runs/48846978442) | `153da0e` | PR #241, first push | Failed: Zend 8.5 and 8.6 print `self` and `parent` in a property's type as the class and its parent, where 8.4 prints them as written; two rows had the 8.4 message in their 8.5 and 8.6 columns, and the parser printed them as 8.4 does. `8b8b2d9` fixes both |
| [48849595678](https://github.com/KaririCode-PHP/parser/actions/runs/48849595678) | `8b8b2d9` | PR #241, CI with selective mutation | Passed: 4,254 tests on PHP 8.5, which lints the 8.5 columns; 488 mutants on the changed lines, 469 killed, 1 escaped (equivalent, below), 18 skipped on time, MSI 99.79 %; on Zend 8.6.0 `inheritance-oracle.php check` found 0 differences in 718 sources |
| [48851624399](https://github.com/KaririCode-PHP/parser/actions/runs/48851624399) | `51dff17` | `main` after #241, CI with selective mutation | Passed: 4,254 tests on PHP 8.5; 488 mutants, 476 killed, the same equivalent escaped, 11 skipped on time, MSI 99.79 %; 0 differences in 718 sources on Zend 8.6.0 |
| [48851624721](https://github.com/KaririCode-PHP/parser/actions/runs/48851624721) | `51dff17` | Instruction gate (ADR-021) | Passed: 0.6720, 0.6729 and 0.6759 (−3.11 %, −2.75 % and −3.69 % against the baseline; 0.6745, 0.6736 and 0.6776 after #237) |

#241 closes the five P0-PHP85 items #237 left open, each checked against Zend 8.4, 8.5 and 8.6:
- Modifier lists Zend refuses as it parses (`zend_modifier_list_to_flags()`, `zend_add_member_modifier()`, `zend_add_class_modifier()`, `zend_add_anonymous_class_modifier()`) are reported by the parse with Zend's message, alone too, at the modifier Zend fails on (code 9634, SPEC-001): a modifier the target refuses, a second visibility or set visibility, a modifier twice, `final` with `abstract`, before a member, a class or an anonymous class. `var` anywhere but alone before a property is the syntax error Zend raises.
- Constant expressions refuse what `zend_is_allowed_in_const_expr()` leaves out (`match`, assignments, `isset`, `empty`, `@`, `print`, `exit`, `include`, `yield`, `list()`, static properties) and `new` as `zend_compile_const_expr_new()` does: where no dynamic initializer is allowed (property defaults, class constants, enum cases), of an anonymous class, a dynamic name or `static`, with an unpacked argument.
- The messages print the class as Zend does: `Private constant C::X …`, `Property C::$p cannot have type void`, `Property C::$p cannot have type ?callable` with the whole type, its classes resolved and `self` and `parent` as each version prints them.
- A by-reference set hook is deprecated from PHP 8.4.
- An anonymous class is named after its parent or first interface, as `zend_generate_anon_class_name()` names it, in a parse alone too.

Found on the way and fixed: a property and a class constant are checked in Zend's order, up to the first error (`public void $p = new X` reports the type, as Zend does); the PHP 8.4 gate called an arrow function in a constant expression a PHP 8.5 closure, which no version takes; `final` with `abstract` moved from the type checker's 9828 to the parse's 9634 (changelog, Changed).

Fixtures and corpora:
- 55 sources join `inheritance-cases.php` (the 8.4 column linted by Zend 8.4.28, which `InheritanceTest` lints again; the 8.5 and 8.6 columns reviewed against php-src 8.5.13 and 8.6.0 and checked by CI's Zend 8.5 and 8.6), 5 join `deprecation-cases.php`. `ModifierRulesTest` proves that the sets the parse looks lists up in hold exactly the lists `ModifierRules::member()` takes, for every list of distinct modifiers and every list with a repetition, for each target; `ModifierListTest` checks codes and spans on the indexed, the budgeted and the long streamed routes.
- Conformance corpus at PHP 8.4, `main` (`3077647`) and the change in one run each: parser alone, 27 php-src sources now report Zend's first message (23 of them were accepted); with the semantic passes, 42 (20 accepted). No package source changes verdict, message or deprecations, and no source is rejected that was accepted.

Infection on the lines changed since `main`, with the gate's settings: the first local run left 25 survivors. Tests and fixture rows killed most; code no input could observe went (a shortcut before an empty slice, a guard of a single class modifier, a scan that read the first modifier twice, a declaration check of parameters, enum cases and constants that found nothing, fallbacks behind an `isset`). One survivor is equivalent:
- `PhpParser.php` 2032 (`LessThan`, `<` → `<=` in `checkedModifiers()`): the token after the list joins it. That token is no modifier: `ModifierRules::member()` and `applied()` pass over it, every list that reaches the check fails on a modifier before it (`var` alone before a property, the one list whose length decides, is a set the parse finds first), and a syntax error at the list's end names that same token either way.

Instruction counts, `main` (`3077647`) and the change measured in one worktree path: nikic −1,803,546 (−0.356 %), own −1,716,305 (−0.124 %) and Symfony −2,106,513 (−0.112 %) instructions per steady pass, `main` reproduced within 1,085. The first form of the change, which summed fields of five bits into keys whose low bits were mostly zero, cost +0.09 % to +0.17 % in collisions of PHP's integer hash; the keys now use the low bits. A member list no longer copies an array.

Local checks before the push: 4,254 tests pass; PHPStan, Psalm and code style pass; complexity with 37 accepted breaches, none new; ArfaConformance passes; the pre-push gate measured 0.6717, 0.6729 and 0.6764.

Progress on the obligations below, without closing them:

- **P0-PHP85**: the five items of #237's list are checked against Zend 8.4, 8.5 and 8.6. Found on the way and still open:
  - `declare(ticks=new X)`: Zend says "declare(ticks) value must be a literal"; the parser accepts it.
  - The PHP 8.6 gate of readonly property defaults ("Readonly property default requires PHP 8.6") comes before Zend's first error under 8.4 and 8.5 (`public readonly int $p = new X` reports the default, where Zend reports the `new`); both reject the source.
  - `new \static`: Zend calls it an invalid class name (`'\static' is an invalid class name`); the parser accepts it, as before #241.
- **P0-MUTATION**: the equivalent above joins the review.

### Evidence update — 2026-12-11, #243 and #244

Recorded `main`: `41816fc8c38e52e065eb1a73d5d5de67431d18ac` (PR #244), after `add79186779c293508a0e956f159f2ccc5c9f2f3` (PR #243).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48874297838](https://github.com/KaririCode-PHP/parser/actions/runs/48874297838) | `36f1e8f` | PR #243, first push | Failed: Zend 8.5 and 8.6 report `function f(): \static {}` as "Type declaration 'static' must be unqualified", because 8.5 makes `static` a built-in name; the row's 8.5 and 8.6 columns had the 8.4 message. `f9a7ff2` fixes the parser and the row |
| [48877551245](https://github.com/KaririCode-PHP/parser/actions/runs/48877551245) | `f9a7ff2` | PR #243, CI with selective mutation | Passed: 4,345 tests on PHP 8.5; 446 mutants on the changed lines, 436 killed, 10 escaped (equivalent, below), MSI 97.76 %; on Zend 8.6.0 `inheritance-oracle.php check` found 0 differences in 840 sources |
| [48879491949](https://github.com/KaririCode-PHP/parser/actions/runs/48879491949) | `add7918` | `main` after #243, CI with selective mutation | Passed: the same figures |
| [48879491772](https://github.com/KaririCode-PHP/parser/actions/runs/48879491772) | `add7918` | Instruction gate (ADR-021) | Passed: 0.6722, 0.6729 and 0.6760 (−3.10 %, −2.74 % and −3.69 % against the baseline; 0.6720, 0.6729 and 0.6759 after #241) |
| [48881559759](https://github.com/KaririCode-PHP/parser/actions/runs/48881559759) | `f5399a7` | PR #244, first push | Failed: Zend 8.5 and 8.6 add `callable` to the reserved words, with `array`; three rows had `\callable` accepted in their 8.5 and 8.6 columns. My first read of `reserved_class_names[]` stopped before `callable`. `eee666b` fixes the list and the rows |
| [48883055274](https://github.com/KaririCode-PHP/parser/actions/runs/48883055274) | `eee666b` | PR #244 | Passed, then superseded: a local probe found `\callable|object` accepted under 8.4, which Zend refuses; `bf6a4b2` and `518cfd2` fix it |
| [48885597780](https://github.com/KaririCode-PHP/parser/actions/runs/48885597780) | `518cfd2` | PR #244, CI with selective mutation | Passed: 4,372 tests on PHP 8.5; 259 mutants on the changed lines, all killed, MSI 100 %; 0 differences in 885 sources on Zend 8.6.0 |
| [48886527807](https://github.com/KaririCode-PHP/parser/actions/runs/48886527807) | `41816fc` | `main` after #244, CI with selective mutation | Passed: 4,372 tests on PHP 8.5; 259 mutants, all killed; 0 differences in 885 sources on Zend 8.6.0 |
| [48886527674](https://github.com/KaririCode-PHP/parser/actions/runs/48886527674) | `41816fc` | Instruction gate (ADR-021) | Passed: 0.6722, 0.6729 and 0.6760, as after #243 (#244 changes no parser code) |

#243 closes the three P0-PHP85 items #241 left open. Each is checked against Zend 8.4, 8.5 and 8.6:
- `declare`, as `zend_compile_declare()` checks it, in its order: a value that is no literal ("declare(ticks) value must be a literal"; a non-literal `encoding` is refused as the source is parsed, "Encoding must be a literal"), then the first-statement rule of `encoding` and of `strict_types`, which 8.5 relaxes after an empty statement, then block mode and the value of `strict_types` (9826).
- Readonly property defaults: with the type checker, Zend's error ("Readonly property C::$p cannot have default value") comes where Zend raises it under 8.4 and 8.5, after the errors of the type and the value, and the PHP 8.6 gate no longer comes first. The changelog lists the move of the reported code (9828 alone, not 9631 first) under Changed.
- A fully qualified `\self`, `\parent` or `\static` names no class wherever Zend resolves a class name (9831, new). In a type, under 8.5 and 8.6, `\static` is a qualified built-in.

#243 also fixed two related gaps:
- The top-level structure checks (namespace placement, code outside a braced namespace) run in `zend_compile_top_stmt()`'s order.
- Constant expressions no longer report what Zend's evaluation drops: the side of `?:`, `??`, `&&` and `||` that a constant the parser folds decides, `[]` and `__LINE__` among them (ADR-016 amendment).

#244 fixes what the review of #243 found in the same code:
- Names in types, as `zend_compile_single_typename()` reads them:
  - Only Zend's built-in names must be unqualified. Under 8.4, `\array` and `\callable` are classes, which removes two false positives; 8.5 reserves both.
  - A relative built-in (`namespace\int`) must be unqualified.
  - `namespace\self`, `namespace\parent` and `namespace\static` are read by their fetch type.
  - A class name may not end in a reserved word (`array` and `callable` join the reserved words in 8.5).
  - A missing class scope comes first in an intersection.
  - A class named as a type keyword stays apart from the keyword's type.
- Relative names outside types, with Zend's message for each context (9831):
  - before `::` of a class constant, as an attribute's name, and after `new` in a constant expression;
  - after `extends` and `implements`, and in a trait's use;
  - in a catch.

Fixtures and corpora:
- `inheritance-cases.php` grows from 718 to 840 sources with #243 and to 885 with #244.
  - Zend 8.4.28 lints the 8.4 column, and `InheritanceTest` lints it again.
  - The 8.5 and 8.6 columns were reviewed against php-src 8.5.13 and 8.6.0, and CI's Zend 8.5 and 8.6 check them. Twice, CI corrected a column that the review had gotten wrong (the runs above).
- `FirstErrorOrderTest` holds 8 sources with two errors each. Zend reports the same first error for each under 8.4, 8.5 and 8.6, and the test checks that the parser reports exactly those two errors, Zend's first one first.
- Conformance corpus at PHP 8.4, with the semantic passes, comparing `main` before each change with the change:
  - #243: 4 php-src sources change (`bug43332_2`, `declare_006` now rejected, `readonly_with_default`, `strict_nested`); verdict agreement +1, message agreement +4.
  - #244: 2 php-src sources change (`scalar_relative_typehint_disallowed`, `namespace_relative_scalar`); verdict and message agreement +2 each.
  - No package source changes in either change, and no source Zend accepts becomes rejected.
  - With the parser alone, the results are identical in both.

Infection on the lines changed since `main`, with the gate's settings:
- #243: 10 escaped mutants, all equivalent:
  - `PhpParser.php` 1389 (`ReturnRemoval`): the return removed is the fast path of `checkEncoding()` for a declare of `strict_types` alone. Without it, the loop finds no `encoding` and reports nothing. Only the instruction count differs; this path is why the cost is +0.012 % on nikic and not more.
  - `PhpTypeChecker.php` 308, 356 and 575 (`DecrementInteger`, `$features = 0` → `-1`): the walk's feature bits only let it skip passes with nothing to check. With every bit set, every pass runs and reports nothing more. Under a budget, the walk already returns every bit (`visitChildren()`).
  - `PhpTypeChecker.php` 364 and 577 (`IncrementInteger`, `DecrementInteger`, `Plus` on `$depth + 1`): the depth decides one thing, whether a declare is nested (`$depth > 1`). Below a fold or a member's parts, a declare can only be inside a function body, so its depth is at least 2 either way.
- #244: all 259 mutants killed.

Instruction counts per steady pass, `main` and #243 measured in one worktree path: nikic +60,863 (+0.012 %), own +101,337 (+0.007 %) and Symfony +35,525 (+0.002 %). #244 changes no parser code.

Local checks before each push: the test suite passes (4,345 tests for #243, 4,372 for #244); PHPStan, Psalm and code style pass; complexity holds with 37 accepted breaches, none new; ArfaConformance passes.

Progress on the obligations below, without closing them:

- **P0-PHP85**: the three items of #241's list are closed. Still open, classified:
  - After `new`, before `::` of a static call or a static property, in `X::class` outside a constant expression, and after `instanceof`, the parser does not check the class scope of `self`, `parent` and `static`, relative or not. For `function f() { return new self; }`, Zend reports "Cannot use "self" when no class scope is active"; the parser accepts it.
  - Reserved words as names: `extends self`, `implements parent`, a trait `use self`, `catch (self $e)`, trait adaptations, a class, interface, trait or enum named by a reserved word, and `use Foo as int`. The parser reports its syntax error ("Expected class name, got 'self'"), not Zend's compile error. Both reject the source.
  - Messages of duplicate and DNF types print canonical names in lowercase, list intersection members in sorted order, and leave the intersection out of "more restrictive" (`(A&I)|A`). For `foo|Foo`, Zend says "Duplicate type Foo is redundant". Both reject the source.
  - Still open from #243's review: default values are not checked against the property type; the messages of built-in attributes lack "(allowed targets: …)"; "Cannot use traits inside of interfaces" is not checked; the limits of ADR-016's approximation remain (its "Left for later" list).
- **P0-MUTATION**: the ten #243 equivalents above join the review.

## Scope and evidence update — 2026-12-11

The stable syntax path returns an AST without injecting semantic services. Optional NameBinder and PhpTypeChecker behavior remains covered when selected, including the NoDiscard rules they call. The [experimental analyses](../experimental-analysis.md) already require explicit invocation. Track their algebra separately for core readiness. P0-ALGEBRA stays open for integral certification. No packaging, public API or certification policy changes here.

- **P0-PHP85** — [Version matrix and runtime scope checks](php84-85-targets.md) at f796441 supersede the runtime scope gap recorded after #244 for the tested forms. The complete differential and other gaps remain open.
- **P0-AST** — PHP 8.4.27 at f796441, default vendor corpus plus census fixtures. Run `php tools/quality/node-kind-census.php` and validate the JSON with `validate_node_kind_census` in `tools/quality/node_kind_validation.py`. Of 98 cases, 91 were directly observed and the seven explicit alternatives validated, zero unresolved. The nikic comparison in `php tools/quality/roundtrip.php` passed 278/278 vendor files and with argument `src` passed 322/322. These filtered local runs leave the full corpus obligation open.

### Evidence update — 2026-12-11, #249 and #250

Recorded `main`: `b9a61eb2e48c80398fed2b4fa737e8d234bd7f11` (PR #250), after `6e6fcab75f460dfd761d6336e3046a5b50b71712` (PR #249).

#249 consolidated #246, #247 and #248, which were closed unmerged. It added the class-scope checks of runtime references and of parent hook calls, Devkit 1.8.0 and Specification 4.6.0, the paired performance comparison, and the competition retiming. #250 is a review of #249 that fixes what the review found.

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48894836009](https://github.com/KaririCode-PHP/parser/actions/runs/48894836009) | `00ea5eb` | PR #249, full distributed mutation | Passed: 22,847 mutants, 21,781 killed, 802 escaped, 188 skipped, MSI 96.46 % (strict 96.39 %), critical path 449 s |
| [48897124602](https://github.com/KaririCode-PHP/parser/actions/runs/48897124602) | `6e6fcab` | `main` after #249, full distributed mutation | **Failed** on runtime alone: 22,847 mutants, 797 escaped, MSI 96.48 % (strict 96.42 %), thresholds met; the runtime guard measured 3,778 worker-seconds against its 3,600 budget (critical path 500 s). The budget was not changed (P0-STABILITY, below) |
| [48897124484](https://github.com/KaririCode-PHP/parser/actions/runs/48897124484) | `6e6fcab` | Instruction gate (ADR-021) | Passed: 0.6722, 0.6729 and 0.6760 |
| [48901859757](https://github.com/KaririCode-PHP/parser/actions/runs/48901859757) | `2637f61` | PR #250, CI with selective mutation | Passed: 4,446 tests on PHP 8.5; 117 mutants on the changed lines, all killed; 0 differences in 902 sources on Zend 8.6.0 |
| [48902841687](https://github.com/KaririCode-PHP/parser/actions/runs/48902841687) | `b9a61eb` | `main` after #250, CI with selective mutation | Passed: the same figures |
| [48902841595](https://github.com/KaririCode-PHP/parser/actions/runs/48902841595) | `b9a61eb` | Instruction gate (ADR-021) | Passed: 0.6722, 0.6729 and 0.6760, as after #244 (neither PR changes the parser alone) |

The review of #249 (#250) checked each claim of #249 again:
- The conformance corpus at PHP 8.4, with the semantic passes, comparing `670eab7` and `6e6fcab`: 6 php-src sources gain Zend's verdict and message (five property-hook tests and `self_class_const_outside_class`). No other source changes; packages are unchanged.
- The NodeKind census reproduces: 98 kinds, 91 observed, 7 alternatives validated. `roundtrip.php` reprints 284 of 284 vendor files and 322 of 322 source files.
- The local gates pass on `6e6fcab`: 4,403 tests, PHPStan, Psalm, code style, and complexity with 37 accepted breaches.

The review found these defects:
- **Selective mutation below the gate.** Infection with the selective gate's settings left 16 of 119 mutants alive on the lines #249 changed in `src/` (MSI 86.6 %). #249's CI ran the full gate instead, whose global MSI does not show a local gap.
- **A false positive, from #243.** Inside the property's own hook, Zend accepts `\parent::$x::get()`; the parser reported "'\parent' is an invalid class name".
- **Hook-call recognition:**
  - false negatives: `namespace\parent::$y::get()`, `parent::$x::{'get'}()`, `parent::${1.5}::get()`, `parent::${1e3}::get()`;
  - a call recognized that Zend does not recognize: `parent::$$y::get()`;
  - a message that printed an escape as written: `"\x78"`;
  - the first-class callable error was missing: "Cannot create Closure for parent property hook call";
  - a closure in a named function declared in a method kept a class scope Zend does not give it.
- **Documentation and configuration:**
  - the changelog did not list the 9830 hook-call errors;
  - the competition job's timeout rose from 40 to 90 minutes for every run.

#250 fixes each of these:
- `ParentHookCall` recognizes and checks the call as `zend_compile_parent_property_hook_call()` does. A name the parser cannot spell as Zend does leaves an ordinary static call: a false negative, never a false positive, and a test pins it.
- `PhpTypeChecker` tracks Zend's class entry: set in a class-like, unset in a named function, inherited by closures.
- Two branches that no input could tell apart left `ClassNameRules`.
- The competition job's timeout is 40 minutes again; only a manual paired run gets 90.

Its evidence:
- 140 mutants on every line changed since `670eab7`, all killed locally (117 in CI).
- 37 hook-call and scope sources against Zend 8.4.28 in `ParentHookCallTest`.
- 17 fixture rows (`inheritance-cases.php`, 885 → 902 sources).
- One more php-src source, `property_hooks/bug003.phpt`, now agrees with Zend.

Progress on the obligations below, without closing them:

- **P0-PHP85**: the class scope of runtime references, which #244's section left open, is now checked (#249, #250). Still open: reserved words as names at the parse level, the messages of duplicate and DNF types, the items #243's review left. Hook calls by a name the parser cannot spell remain false negatives.
- **P0-STABILITY**: the full gate of `main` after #249 failed its runtime guard (3,778 worker-seconds of 3,600) with every quality threshold met; the population has grown from 21,829 mutants at `v4.15.0` to 22,847. The budget is not raised: the open item stays the guard's robustness to runner contention and the cost of the population.
- **P0-PHP86**: #249 marked the obligation closed, narrowing it to target delivery (#161, #162), and ticked the checklist sub-items on that basis. The review found no evidence for PHP 8.6 newer than #161 and #162; the maintainer decides whether the narrower criterion stands.
- **P0-MUTATION**: no new equivalents; the full gate's 797 to 802 escaped mutants remain to be classified.

### Evidence update — 2026-12-12, P0-PHP86 and #252

Recorded `main`: `fb518d475279b06061d07d862f4217e692b79c67` (PR #252), after `9dc5e14ea3c41b0acb26a6fd4ffffe96293db117` (PR #251).

#249 closed P0-PHP86 on a criterion narrowed to target delivery, citing only the evidence of 2026-12-04. The criterion of this ledger before #249 is the one checked here: normative feature inventory, version gates, syntax, AST, semantic and printer support, and target-specific oracles.

**Method.** The Zend verdicts are those the v4.15.0 conformance run ([48814986465](https://github.com/KaririCode-PHP/parser/actions/runs/48814986465)) recorded under Zend 8.4.28, 8.5.13 and 8.6.0 for 42,941 sources. A verdict depends on the source only, so the parser's side was replayed locally for each revision. Replaying `e3fa6e1` reproduces CI's parser verdicts on all 42,941 sources. The inventory was checked against three sources: the grammar diff of `zend_language_parser.y` (8.5.13 → 8.6.0), the compile-time messages of `zend_compile.c` and `zend_inheritance.c` added in 8.6, and UPGRADING. Each change is in [php86-readiness.md](php86-readiness.md).

**What was right on `9dc5e14`:**
- Verdicts with the semantic passes: 99.65 % of php-src and every package under Zend 8.6.
- Deprecations: none differs on the sources Zend 8.5 and 8.6 judge differently.
- AST: identical to nikic/php-parser's on 834,112 calls and 1,487,911 spans.

**What was not, classified nowhere:**
- **(a)** `parent::$a::set(?)` was accepted; Zend 8.6 refuses the closure (`partial_application/hook.phpt`).
- **(b)** Zend's message on 1 of 12 php-src partial-application errors. The parser also rejected what Zend 8.6 compiles: `f(a: ?, a: 1)`, `$o?->f()(?)`, `$o?->c::f(?)`, `$this?->f(?)`, and these errors in an operand Zend skips.
- **(c)** Override on constants: Zend's message on 0 of 9.
- **(d)** The printer had not been compiled by Zend 8.6 since it changed after the review: Zend 8.4 compiles the prints of the sources it compiles, but 394 sources compile only under 8.5 and 8.6.
- Older than 8.6: `$o?->f(...)` was accepted on every target (`first_class_callable_012`, `_013`). Two constant-expression callables of 8.5 had another message, and a heredoc function name was rejected.

[#252](https://github.com/KaririCode-PHP/parser/pull/252) fixes (a) to (c) and the older items, as php-src 8.6.0 compiles a call that creates a closure:
- **Argument layout** (`zend_compile_args_ex()`): the first argument out of place gets Zend's message.
- **Nullsafe check** (`zend_compile_method_call()`): only on method calls, through the fetches of the short-circuit chain, with `$this` exempt. That includes `${"th" . "is"}`, which Zend's parser joins into `$this`.
- **Operands Zend skips**: the errors are not reported there.
- **Parent hook calls**: a partial application of one is a closure Zend refuses.
- **Override on constants**: Zend's message, naming the class.

`conformance.yml` now runs the printer round trip of [php86-review.md](php86-review.md) §3 under Zend 8.6, which closes (d).

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48922782211](https://github.com/KaririCode-PHP/parser/actions/runs/48922782211) | `7d46076` | PR #252, first push | **Failed** in the Zend 8.6 job. A fixture row expected `${"th" . "is"}?->f(...)` to be an error; Zend 8.6 compiles it, because its parser joins the literals into `$this`. The parser made the same mistake; the second commit fixes both |
| [48923978347](https://github.com/KaririCode-PHP/parser/actions/runs/48923978347) | `32a8a6b` | PR #252, CI with selective mutation | Passed: 4,579 tests; 193 mutants on the changed lines, all killed; 0 mismatches in the Zend 8.6 oracles, 28 new verdict rows among them; 0 differences in 902 sources (`inheritance-cases.php`) |
| [48924491036](https://github.com/KaririCode-PHP/parser/actions/runs/48924491036) | `fb518d4` | `main` after #252, CI with selective mutation | Passed: the same figures |
| [48924490952](https://github.com/KaririCode-PHP/parser/actions/runs/48924490952) | `fb518d4` | Instruction gate (ADR-021) | Passed: 0.6722, 0.6728 and 0.6761 (pre-push on `32a8a6b`: 0.6723, 0.6732 and 0.6766) |
| [48924534068](https://github.com/KaririCode-PHP/parser/actions/runs/48924534068) | `fb518d4` | Conformance corpus and printer round trip under Zend 8.6 (dispatch) | Passed. Parser alone under 8.6: 26,527 php-src sources and 15,807 packages agree (+2, the two nullsafe first-class callables), 1 valid source rejected (`stack_limit_013`). Printer: 42,029 sources printed; Zend 8.6 compiles every print; 0 reparse errors; nikic gives 4 prints another AST (trailing empty destructuring entries); 25 prints lose a deprecation bound to spelling (non-canonical casts, `case …;`). These are the review's figures after D1–D3, the printer's contract |

Replay with the semantic passes, main (`9dc5e14`) → this change, against each Zend's verdicts:

| Target | Agree | Rejects what Zend compiles | Accepts what Zend rejects | Deprecations differing |
|---|---|---|---|---|
| 8.6 | 42,847 → 42,850 | 6 → 6 | 88 → 85 | 0 → 0 |
| 8.5 | 42,853 → 42,855 | 1 → 1 | 87 → 85 | 0 → 0 |
| 8.4 | 42,856 → 42,858 | 1 → 1 | 84 → 82 | 0 → 0 |

The six under 8.6:
- Five are sources whose classes `php -l` does not link: an enum, or a class using a trait. The parser reports the fatal error each php-src test expects, with its exact message.
- The sixth is `stack_limit_013`, by design.

Message parity: Zend's message on 33 of the 34 php-src 8.6.0 sources about partial application, first-class callables and Override on constants that Zend rejects (13 on `9dc5e14`). The one left, `constexpr_008`, is a syntax error, whose message is the parser's (SPEC-001, 9601).

Of the 1,476 sources php-src 8.6.0 adds, the parser and Zend 8.6 differ on seven:
- the five linking cases above;
- `builtin_functions/builtin_in_write_context_error1` and `_error2`, writes through a built-in's result, an older gap listed in [php86-readiness.md](php86-readiness.md).

No source Zend rejects only under 8.6 is accepted.

Progress on the obligations below:

- **P0-PHP86**: closed again on the criterion above; see the obligation line. Two orders of errors differ from Zend's while both reject the source; [php86-readiness.md](php86-readiness.md) lists them.
- **P0-PHP85**: the nullsafe first-class callables and the constant-expression callables are fixed on every target. #253 identified five missing target checks of `#[\Attribute]` on an abstract class, an enum, an interface or a trait, and on a global constant (`Attribute_on_abstract`, `_enum`, `_interface`, `_trait`, `must_target_const-internal`).
- **P0-RELEASE**: every published release now attaches the printer round trip under Zend 8.6 to its conformance run.

### P0-PHP85 follow-up to #253 — built-in Attribute targets

The semantic pass checks the five targets recorded above. PHP 8.4 accepts
the four class-like declarations and rejects attributes on a global constant
at parse time. From 8.5 the built-in validator rejects the four declarations
and the target mask rejects the constant. Delayed validation suppresses
target diagnostics while repeatability remains a separate check.

Local replay on PHP 8.4.27 against the FILE and EXPECTF sections of the five
php-src tests above matched all five fatal messages for each parser target
(8.5.13 and 8.6.0 fixtures). This compares recorded expectations.
The host lint matrix in `SemanticConformanceClosureTest` checks live Zend
verdicts separately. Full P0-PHP85 remains open pending corpus verification
and the other acceptance criteria.

### Review of #254 — 2026-12-12

Recorded `main`: `2d0e0b2a84417b3436441008007bc36b6422ee46` (PR [#254](https://github.com/KaririCode-PHP/parser/pull/254)), after `aa1972511aaea9208bca605b051f2ce6b7ea6087` (PR #253). An independent re-check of the follow-up above against Zend's verdicts; the section above records no run.

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48963464438](https://github.com/KaririCode-PHP/parser/actions/runs/48963464438) | `7e68ae6` | PR #254, CI with selective mutation | Passed: 4,580 tests (76 skipped); 52 mutants on the changed lines, all killed; 0 mismatches in the Zend 8.6 oracles |
| [48964469635](https://github.com/KaririCode-PHP/parser/actions/runs/48964469635) | `2d0e0b2` | `main` after #254, CI | Passed: the same figures |
| [48964469632](https://github.com/KaririCode-PHP/parser/actions/runs/48964469632) | `2d0e0b2` | Instruction gate (ADR-021) | Passed: 0.6722, 0.6728 and 0.6761, as before #254 |

Replay with the semantic passes, `aa19725` → `2d0e0b2`, against the verdicts of run [48814986465](https://github.com/KaririCode-PHP/parser/actions/runs/48814986465) (Zend 8.4.28, 8.5.13 and 8.6.0, 42,941 sources):

| Target | Agree | Rejects what Zend compiles | Accepts what Zend rejects | Deprecations differing |
|---|---|---|---|---|
| 8.6 | 42,850 → 42,858 | 6 → 6 | 85 → 77 | 0 → 0 |
| 8.5 | 42,855 → 42,863 | 1 → 1 | 85 → 77 | 0 → 0 |
| 8.4 | 42,858 → 42,861 | 1 → 1 | 82 → 79 | 0 → 0 |

#254 fixes the five 8.5 sources and three more on every target, the target and repeat checks of `#[\Attribute]`:
- `attributes/008_wrong_attribution`;
- `024_internal_target_validation`;
- `025_internal_repeatable_validation`.

All eight carry Zend's exact message. Without the semantic passes nothing changes, and no source Zend compiles is newly rejected.

The review found the following. Each is a message difference, or a source both reject:

- **Changelog**: #254 added no entry; this change adds it.
- **Repeated built-in attributes**: Zend reports a repeat at the first occurrence, after that occurrence's target check and before its validator, and names the attribute as written there. The parser reports it at the second occurrence, with the attribute's canonical name. So when the first occurrence also fails a validator (`#[Attribute, Attribute] abstract class A {}` on 8.5), the parser reports the validator's message instead.
- **Other built-in attribute messages under 8.6** (P0-PHP85, 13 php-src tests):
  - `#[\Deprecated]` on a class, an enum or an interface: the message lacks the kind and the namespace (`deprecated/error_on_class`, `_enum`, `_interface`).
  - Target errors of the other built-in attributes lack "(allowed targets: …)" (`constants/constant_listed_as_target-internal`).
  - Six `#[\NoDiscard]` messages (`nodiscard/unsupported_*`).
  - `#[\AllowDynamicProperties]` names a namespaced class without its namespace.
- **Accepted on every target though Zend rejects them** (P0-PHP85):
  - unpacking in attribute arguments (`026_unpack_in_args`);
  - a dynamic class name in an attribute argument's class constant (`018_fatal_error_in_argument`).

### P0-PHP85 — native attribute diagnostics after #255

Local comparison with the tree at `0317b6e`, using the semantic passes
and PHP 8.4.27 as the host and lint oracle, covered the same 42,941
extracted sources. Verdict agreement rose from 42,861 to 42,863.
Only `018_fatal_error_in_argument` and `026_unpack_in_args` changed
verdict, both to rejection. All 47 changed first messages matched the
recorded oracle, including those two. No package verdict changed.

For **each** of the Php85 and Php86 parser targets the first message
matched the corresponding php-src 8.5.13 and 8.6.0 FILE/EXPECTF pairs
in 15 of 15 cases. These are the two above, three deprecated/error_on_*
cases, constant_listed_as_target-internal, six nodiscard/unsupported_*
cases and three return_type_will_change_*_error cases. These comparisons use the recorded fixture expectations.

[PR #257](https://github.com/KaririCode-PHP/parser/pull/257) at `0bdaadf`
passed [CI 48967429721](https://github.com/KaririCode-PHP/parser/actions/runs/48967429721),
including the PHP 8.6 differential oracles. Separately, the semantic replay
against the recorded Zend results of [run 48814986465](https://github.com/KaririCode-PHP/parser/actions/runs/48814986465)
checked every source ID in order against the extracted corpus for both
`0317b6e` and `0bdaadf`. Both targets gained the same two verdicts as 8.4,
with no new rejection of valid code. Each agreed on all 15,808 packages.

| Zend oracle | Agreement before | After, of 42,941 | Valid rejected | Invalid accepted | Changed first messages matching exactly |
|---|---:|---:|---:|---:|---:|
| 8.5.13 | 42,863 | 42,865 | 1 | 75 | 36/36 |
| 8.6.0 | 42,858 | 42,860 | 6 | 75 | 16/17 |

The single 8.6 difference is the NUL-delimited filename and generated ID
after `class@anonymous` in `gh10377_1`. This replay compared verdicts and
first errors only. It did not compare deprecations or printer output.

[Selective mutation](https://github.com/KaririCode-PHP/parser/actions/runs/48967429721/job/150611228149)
killed 186 of 188 at `0bdaadf`. The follow-up changes only tests and records.

- `63413c6060a8c5e5140812b3dc5fce55` removed case folding in NoDiscardRules.
  The new mixed-case magic method test fails against that exact substitution
  and passes against the original.
- `4b1ca45575c57690d5c2df0c684403ce` removes the classLabel fallback.
  Equivalent for the current AST. The only callers are class validators
  guarded by TARGET_CLASS. Only ClassNode, InterfaceNode, TraitNode and
  EnumNode map to that mask and each has its own match arm. Revisit if
  targetMask gains another class-like type. No suppression was added.

Additional tests cover first-occurrence spelling, precedence over class
validators, delayed validation, imports and namespaced declarations.
Anonymous readonly classes use the stable class@anonymous label without
Zend's process-specific suffix. P0-PHP85 remains open.
Local PHPUnit on PHP 8.4.27 reported 4,581 tests, 189,004 assertions,
76 skipped. No gate or baseline was changed.

### P0-PHP85 — typed literal initializers

Compared with `a2394c0`, the semantic pass rejects 17 additional invalid
sources on each target. Each first error agrees with Zend. The replay
checked all 42,941 source IDs in order against the local 8.4.27 lint
results and the 8.5.13 and 8.6.0 Zend verdicts from [run 48814986465](https://github.com/KaririCode-PHP/parser/actions/runs/48814986465).
Every target still agrees on all 15,808 package sources.

| Oracle | Agreement before | Agreement after | Valid rejected | Invalid accepted |
|---|---:|---:|---:|---:|
| 8.4.27 | 42,863 | 42,880 | 1 | 60 |
| 8.5.13 | 42,865 | 42,882 | 1 | 58 |
| 8.6.0 | 42,860 | 42,877 | 6 | 58 |

The check handles literal scalars, signed numbers, integer overflow and
flat arrays with known scalar keys and values. Symbolic references, array
unpacking and expressions needing general constant folding are outside
this check. The replay compared verdicts and first errors only. It did
not rerun printing or deprecation comparisons. P0-PHP85 remains open.

[PR #258](https://github.com/KaririCode-PHP/parser/pull/258) passed
[CI 48969551423](https://github.com/KaririCode-PHP/parser/actions/runs/48969551423)
at `1e7dbc4` with 122 of 128 selected mutants killed. Follow-up tests
detect five of the six substitutions locally (signed nonnumeric operands,
two missing-item guards, heredoc and boolean type reporting).
The remaining NullSafeMethodCall mutant `294adf1c55c981dbcc79676c37f62742`
is equivalent for the current callers. Both calls to printed() use the
owner type already checked as a TypeNode by checkOwner(). TypeShape::fromNode
returns a shape for every TypeNode. Recheck if printed() gains a caller
without that precondition. No filtering or suppression was added.

Local PHP 8.4.27 PHPUnit reported 4,583 tests, 189,215 assertions and 76
skips. The host lint cases include widening, promotion, deferred array
values and incompatible parameter, property and class constant types.

### Review of #256, #257 and #258 — 2026-12-12

Recorded `main`: `8d83967da6d9e85b30ff7ba76db1453fa27fd34e` (PR #258), after `0317b6e` (PR #255). An independent check of the three changes: #256 in CI, #257 and #258 against Zend's verdicts. #256 left no record here; the runs below are its evidence.

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48966705931](https://github.com/KaririCode-PHP/parser/actions/runs/48966705931) | `b78301a` | PR [#256](https://github.com/KaririCode-PHP/parser/pull/256), ten x64 shards | **Failed** the runtime guard: 3,683.8 worker-seconds. 22,968 mutants, 781 escaped, 58 errors, 15 timeouts, 185 time-skipped; MSI 96.57 %, strict 96.51 % |
| [48969125588](https://github.com/KaririCode-PHP/parser/actions/runs/48969125588) | `d9fb7e6` | PR #256 with `main` (#257) merged, x64 shards | **Failed** the runtime guard: 4,185.2 worker-seconds. 23,009 mutants, 777 escaped, 100 errors, 12 timeouts, 258 time-skipped; MSI 96.58 %, strict 96.53 % |
| [48971795053](https://github.com/KaririCode-PHP/parser/actions/runs/48971795053) | `7a6790a` | PR #256, ARM64 shards, fewer PHP extensions, optimized class map; the source is that of the run above | Passed: 3,571.9 worker-seconds, critical shard 510.7 s. 23,003 mutants, 777 escaped, 55 errors, 13 timeouts, 240 time-skipped; MSI 96.59 %, strict 96.53 % |
| [48973209879](https://github.com/KaririCode-PHP/parser/actions/runs/48973209879) | `8d83967` | `main` after #256 and #258, CI | Passed |
| [48973209850](https://github.com/KaririCode-PHP/parser/actions/runs/48973209850) | `8d83967` | Instruction gate (ADR-021) | Passed: 0.6722, 0.6728 and 0.6761 |

**#256.**
- **What did not change**: no threshold, Infection timeout, partition, worker count, mutator, budget or Infection setting. Job timeouts were only added, and installs now run without Composer scripts and plugins.
- **What did change**: the source of the last two runs is the same, yet the runs differ.

| | x64 run | ARM64 run |
|---|---:|---:|
| Mutants | 23,009 | 23,003 |
| Shard 8 mutants | 3,524 | 3,529 |
| Shard 9 mutants | 3,058 | 3,047 |
| Escaped | 777 | 777 |
| Time-skipped | 258 | 240 |
| Errors | 100 | 55 |

  - The two escaped counts are equal, but the sets are not: shards 3, 5 and 8 count 30, 118 and 116 on x64 and 28, 119 and 117 on ARM64.
  - The extensions the ARM64 run no longer loads do not explain this: the one extension a test requires, `tokenizer`, is still loaded. The machine, the extensions and the class map changed in one step, so the 613 s gain cannot be split among them.
- **Time**: two x64 runs of nearly the same source measured 3,683.8 and 4,185.2 worker-seconds. One shard took up to 40 % more or less from one run to the next. The ARM64 pass is one sample, with 28 s of margin. P0-STABILITY stays open: the identities that differ between machines and the margin both need explaining.

**#257 and #258.** Replay with the semantic passes, `0317b6e` → `8d83967`, against the verdicts of run [48814986465](https://github.com/KaririCode-PHP/parser/actions/runs/48814986465):

| Target | Agree | Rejects what Zend compiles | Accepts what Zend rejects | Deprecations differing |
|---|---|---|---|---|
| 8.6 | 42,858 → 42,877 | 6 → 6 | 77 → 58 | 0 → 0 |
| 8.5 | 42,863 → 42,882 | 1 → 1 | 77 → 58 | 0 → 0 |
| 8.4 | 42,861 → 42,880 | 1 → 1 | 79 → 60 | 0 → 0 |

- **Verdicts**: each target rejects 19 more sources, 2 because of #257 and 17 because of #258. Each has Zend's exact message on each target. The figures #257 and #258 record above are confirmed.
- **Messages**: under 8.6, the php-src attribute tests now carry Zend's message on 53 of 54 (41 before #257). The one left is a syntax error.
- **Valid code**: no valid source is newly rejected. I also ran 27 valid literal defaults on 8.4 to 8.6, and all were accepted. They covered:
  - an integer for a float;
  - arrays for `iterable`;
  - `mixed`;
  - `true` and `false` types;
  - implicitly nullable and promoted parameters;
  - overflowing integers;
  - `__LINE__`;
  - typed constants of enums, interfaces and traits.
- **Equivalent mutant**: the one #258 calls equivalent is equivalent. `TypeShape::fromNode()` returns a shape for every `TypeNode`.

Found in the review, under P0-PHP85. Each is either a message difference or a source Zend rejects that the parser accepts:

- **Dynamic class names in constant expressions.** #257 gives Zend's "Dynamic class names are not allowed in compile-time class constant references" only for `$x::C` and `$x->p::C`. Zend checks the class constant before its parts, so it gives that message for any class that is not a literal name.
  - `$a[0]::C`, `f()::C` and `A::$b::C` get "Constant expression contains invalid operations".
  - `(A)::C` is accepted.
- **`#[\NoDiscard]` on a void or never closure inside a class.** Zend says "method" for any function it compiles while a class is active; the parser says "function".
- **Anonymous classes.** Zend names an anonymous class after its parent or its first interface (`P@anonymous`).
  - The new `#[\Deprecated]` and `#[\AllowDynamicProperties]` messages always print `class@anonymous`.
  - `#[\NoDiscard]` on an anonymous class's constructor leaves the class out ("Method __construct cannot be #[\NoDiscard]").

### P0-STABILITY — the x64 and ARM64 gates of #256, mutant by mutant — 2026-12-12

Compared: run [48969125588](https://github.com/KaririCode-PHP/parser/actions/runs/48969125588), on x64 (merge commit `9be7850`), and run [48971795053](https://github.com/KaririCode-PHP/parser/actions/runs/48971795053), on ARM64 (merge commit `1a8c49f`). The two runs had the same:
- sources and tests;
- Infection and PHPUnit configurations;
- lock files;
- paths for each shard.

I matched the shard reports mutant by mutant, by file, line, mutator and diff:

| Outcome | Mutants |
|---|---:|
| Same verdict in both runs | 22,674 |
| Moved between killed and escaped | 0 |
| Moved between killed and errored | 54 |
| Listed in one run, skipped on time in the other | 38 |
| Made by one run only (`LogicalOr` state) | 20 |

- **Killed and errored.** 52 of the 54 are in shard 1 (`PhpLexer.php`). On x64 the PHPUnit process stops after its header or a few dots; on ARM64 a test fails first. Either counts as a detection.
- **Skipped on time.** 10 are listed on x64 only and 28 on ARM64 only; each was skipped on time in the other run. In every shard, removing them leaves both runs with the same number of skips.
- **Made by one run only.** These are `LogicalOr` mutants of `$x instanceof A || $x instanceof B`: 13 on x64 (1 in shard 8, 12 in shard 9) and 7 on ARM64 (6 in shard 8, 1 in shard 9). Their cause is the one #209 found:
  - Infection 0.35.10's `LogicalOr` remembers the variable of the first such pair it meets, across files.
  - It then mutates every later pair on another variable, and applies its usual reflection test only to pairs on the same variable.
  - Infection meets the files in the order the checkout's file system lists them, and the two runner images list them differently.

  Replaying `LogicalOr::canMutate` over a shard's files gives each run's set exactly, given which pair comes first:
  - **Shard 8**: with `TypeDeclarationRules.php` 235 (`$owner`) first, the replay gives ARM64's six `$node` mutants. With a `$node` pair first, it gives x64's one `$owner` mutant.
  - **Shard 9**: with `OverrideLookupCache.php` 50 (`$member`) first, it gives x64's twelve. It also marks three pairs inside `\assert()` calls in `PhpTypeChecker.php`, which no run mutates because no test covers them.

  Infection's `master` (`022ad43`, 2026-12-11) keeps the same state and still lists files unsorted.
- **Population.** The runs differ by these mutants alone: 23,009 = 23,003 + 13 − 7.
- **Escaped.** Both runs have 777, but not the same 777. Each of these was skipped on time in the other run:
  - escaped on x64 only: `ExpressionParser.php` 2137 (`IncrementInteger`, `DecrementInteger`);
  - escaped on ARM64 only: `Php84CompatibilityRules.php` 65 (`UnwrapArrayValues`) and `TokenCursor.php` 555 (`GreaterThan`).

In shards 4 to 9 these pairs use more than one variable. So in those six shards, the number of `LogicalOr` mutants depends on the file order, and no configuration of this repository fixes that order: Infection's source collector offers no sort.

- **P0-STABILITY**: the identities that differ between #256's two runs are explained by causes already known. Still open:
  - the runtime margin (one pass, 28 s under the limit);
  - a population that does not depend on the runner's file order. That needs a change in Infection: a stateless `LogicalOr` and `LogicalAndAllSubExprNegation`, or sorted sources.

### P0-PHP85 — the edge cases from the review of #257 — 2026-12-12

Recorded `main`: `fdba1b61b4bb803f6fb68072f0eec500372d74b7` (PR #261), which fixes the edge cases listed in the review of #256 to #258.

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48980576262](https://github.com/KaririCode-PHP/parser/actions/runs/48980576262) | `b9abbfb` | PR [#261](https://github.com/KaririCode-PHP/parser/pull/261), CI | Passed, with the Zend oracle on PHP 8.4 and 8.5; selective mutation: 149 mutants, 148 killed, 1 escaped (below) |
| [48981359199](https://github.com/KaririCode-PHP/parser/actions/runs/48981359199) | `fdba1b6` | `main` after #261, CI | Passed |
| [48981359177](https://github.com/KaririCode-PHP/parser/actions/runs/48981359177) | `fdba1b6` | Instruction gate (ADR-021) | Passed: 0.6722, 0.6728 and 0.6761, as before #261 |

- **Constant expressions.** Zend checks the class of `X::C` before the operands below it, once `zend_eval_const_expr()` has folded what it can (`zend_compile_const_expr_class_const()`, php-src 8.4 to 8.6). The parser now does the same: a class Zend cannot fold gets "Dynamic class names are not allowed in compile-time class constant references". That covers:
  - an offset of a variable, a call, `new`, a closure and a static property;
  - an operation on any of them.

  Three kinds of case change:
  - Already rejected, with another message: `$a[0]::C`, `f()::C`, `A::$b::C` and `(1 + $x)::C`.
  - Accepted before, now rejected:
    - `(new A)::C`;
    - a closure or a first-class callable there (PHP 8.5, 8.6);
    - `static::{'C'}`, which now gets Zend's `"static::" is not allowed in compile-time constants`.
  - Still accepted: a class that a constant may turn into a string.

  87 such sources, compiled by Zend 8.4.28 and checked by the parser for `Php84`, agree on the verdict and the first message: 30 on `d826aa8`, 77 on `fdba1b6`. Nine rows of the Zend oracle test check the verdicts of the new rejections and of the accepted folds on each PHP version CI runs.
- **`#[\NoDiscard]`.** Zend words its errors by the class it compiles in (`CG(active_class_entry)`), in 8.5.13 as in 8.6.0. The parser now does the same:
  - a closure or an arrow function in a class is a method;
  - a function declared by name in a method is a function;
  - the magic methods of traits, interfaces, enums and anonymous classes name their class.
- **Anonymous classes.** The `#[\AllowDynamicProperties]` and `#[\Deprecated]` errors name an anonymous class after its parent or first interface (`P@anonymous`), as `zend_generate_anon_class_name()` does. Zend 8.4.28 prints the same names.
- **Corpus.** A replay against the verdicts of run [48814986465](https://github.com/KaririCode-PHP/parser/actions/runs/48814986465) on 8.6, 8.5 and 8.4 changes no verdict and no message:
  - agreement stays at 42,877, 42,882 and 42,880;
  - Zend's message stays on 682 of 911, 698 of 1,087 and 698 of 1,285 rejected sources.
- **Mutation.** The one mutant left removes the default arm of `BuiltinAttributeRules::classLabel()`. That arm is unreachable, because only class-likes get there. The review of #257 recorded this mutant as equivalent.

Still open under P0-PHP85, classified:
- **Constants at compile time.** `(A)::C`, `A[0]::C`, `(A ? 'B' : 'C')::C`, `(A::B)::C` and an unqualified `PHP_EOL` in a namespace are accepted. A fresh Zend process rejects them when it does not know the constant or class at compile time, and accepts them when it does: with an internal constant, or without OPcache after an earlier definition. The parser does not know Zend's constants (ADR-016 amendment).
- **A class folded to another type.** `(false && $x)::C` gets Zend's "Illegal class name". The parser reports that message for a literal (`(1)::C`) but not for an operation it would have to fold.
- **Version errors first.** For `Php84`, a closure, a first-class callable or a cast in that place gets the parser's "… requires PHP 8.5". Zend 8.4 gives "Dynamic class names…", because its class check comes first.
- **NoDiscard before the body.** `#[\NoDiscard]` on a void or never function whose body also returns a value gets "A void function must not return a value" first. Zend checks the attribute before it compiles the body, so it reports the `#[\NoDiscard]` error.

### P0-PHP85 — returns, generators and statements, wave 1 of the remaining divergences — 2026-12-12

Recorded `main`: `b3d534db238f49e153aa3b1c7f4c03e705c5ac7d` (PR #263). After the review of #256 to #258, 58 sources that Zend 8.5 and 8.6 reject were still accepted (60 for 8.4). #263 is the first of three waves on them.

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48988224525](https://github.com/KaririCode-PHP/parser/actions/runs/48988224525) | `dd6ad27` | PR [#263](https://github.com/KaririCode-PHP/parser/pull/263), CI | Passed, with the Zend oracle on PHP 8.4 and 8.5; selective mutation: 279 mutants, 278 killed, 1 error, none escaped |
| [48989239049](https://github.com/KaririCode-PHP/parser/actions/runs/48989239049) | `b3d534d` | `main` after #263, CI | Passed |
| [48989239048](https://github.com/KaririCode-PHP/parser/actions/runs/48989239048) | `b3d534d` | Instruction gate (ADR-021) | Passed: 0.6729, 0.6737 and 0.6767, against 0.6722, 0.6728 and 0.6761 before #263 |

- **Returns.** A return is checked once its value is compiled (`zend_emit_return_type_check()`):
  - `return;` in a typed callable, with Zend's did-you-mean when the type takes null;
  - "method" for a callable in a class;
  - a get hook returns its property's type and a set hook returns void;
  - an arrow function returns its body after the body is compiled.
- **Generators.** The parser flags a function whose own body yields, as Zend's parser does (`ZEND_ACC_GENERATOR`). The checker reads that flag, and scans no body. Zend's errors that were missing:
  - a declared type that takes no Generator, checked between the parameters and the body (`zend_mark_function_as_generator()`);
  - a `yield` in file code;
  - a `yield from` in a by-reference generator.
- **Statements and declarations.** Each of these was accepted and now gets Zend's error:
  - `try` without `catch` or `finally`, and `case` outside an enum;
  - nested class declarations, a custom `assert()` and a trait in an interface;
  - a static variable declared twice in one function (9701, the first time this code is emitted);
  - interface property modifiers, in Zend's order;
  - `static` or `abstract` in a trait alias.
- **Hooks in WriteContext.** A hook's body is a function of its own. A by-reference get hook that returns a nullsafe chain is now rejected. A get hook of a class declared in a by-reference function was rejected before, and now is not: that was a false rejection on `main`.
- **Corpus.** A replay against the verdicts of run [48814986465](https://github.com/KaririCode-PHP/parser/actions/runs/48814986465), comparing `fdba1b6` with `b3d534d`:

  | Target | Agree | Valid rejected | Invalid accepted | Zend's message on rejected |
  |---|---|---|---|---|
  | 8.6 | 42,877 → 42,898 | 6 → 6 | 58 → 37 | 681 → 705 of 911 |
  | 8.5 | 42,882 → 42,903 | 1 → 1 | 58 → 37 | 698 → 722 of 1,087 |
  | 8.4 | 42,880 → 42,901 | 1 → 1 | 60 → 39 | 698 → 722 of 1,285 |

  On each target, 21 sources move from accepted to Zend's error, and none moves the other way. The script that counts messages gives 681 on `fdba1b6` for 8.6. The previous section recorded 682 for the same tree.
- **Mutation.** Locally, on the changed lines: 279 mutants, none escaped, 2 skipped on time. Both were killed in CI, where nothing was skipped. A first round left 11 escaped mutants, and each was closed:
  - Some were in a second walk over the callable's children. That walk is gone: the callable's parts are visited at its own depth, and the generator flag removed the body scans.
  - Others were closed by new tests (`return \NULL;`, `self` and `parent` generators, two invalid alias modifiers) or by a set that reads its values (`?? false`).

Still open after #263, classified (37 sources for 8.5 and 8.6, 39 for 8.4):
- **Wave 2: names and imports.** 18 sources: imports against names taken in their namespace section, redeclaration of a local import, `const NULL`, `namespace namespace`, and a function declared twice at the top level.
- **Wave 3: writes and calls.** 16 sources:
  - `$GLOBALS[]`, list references to a value or a nullsafe chain, and `[]` read as an argument;
  - a built-in function's result written (`strlen()` three times);
  - `(1+1)::class`, `(-0)::$p` and a method name that is not a string;
  - `[...42]`, a positional argument after unpacking, and an attribute's duplicate named argument.
- **The internal function table.** Three sources: `function strlen() {}`, and `openssl_sign()` declared twice. Zend rejects them because the function exists in its build: `strlen` in every build, `openssl_sign` only with ext/openssl. The parser has no table of each target's internal functions. A build-dependent function cannot be rejected without rejecting code that some PHP builds compile.
- **8.4 only.** `gh19719` (twice): `declare(strict_types=1)` after a closing and an opening tag. PHP 8.4 rejects it, and PHP 8.5 accepts it.
- **Valid rejected, by design.** `stack_limit_013` (the parser's recursion limit), and on 8.6 the five link-time `#[\Override]` constant cases (already recorded).

### P0-PHP85 — names and imports, wave 2 of the remaining divergences — 2026-12-12

Recorded `main`: `3e6499e7301496093de1ed0253b14c395e34f0d4` (PR #264). The PR also added the record of #263, above.

| Run | Exact head | Purpose | Observed result |
|---|---|---|---|
| [48990108539](https://github.com/KaririCode-PHP/parser/actions/runs/48990108539) | `e533b05` | PR [#264](https://github.com/KaririCode-PHP/parser/pull/264), CI | Passed, with the Zend oracle on PHP 8.4 and 8.5; selective mutation: 148 mutants, 147 killed, 1 skipped on time, none escaped |
| [48993246278](https://github.com/KaririCode-PHP/parser/actions/runs/48993246278) | `3e6499e` | `main` after #264, CI | Passed |
| [48993246273](https://github.com/KaririCode-PHP/parser/actions/runs/48993246273) | `3e6499e` | Instruction gate (ADR-021) | Passed: 0.6729, 0.6735 and 0.6767 |

- **Imports and declarations.** Zend keeps the symbols each namespace section declares (`FC(seen_symbols)`). `NameScope` now keeps them too, with the section's function imports. Each of these was accepted and now gets Zend's error (9702, the first time this code is emitted):
  - an import of a name that a symbol of its kind declared before it takes, a conditional or nested declaration included, or that an import of its kind took;
  - a class, function or constant declared with a name an import took.

  As in Zend, a section starts empty. A constant declared in a namespace written in other than lower case is not found by an import: Zend keys the constant as declared and the import in lower case.
- **Declarations.** Each of these was accepted:
  - a function the file declares twice at the top level, in a namespace or a top-level block too (9701). The error comes once the body is compiled, and names the line, since a parse has no file name;
  - `const NULL`, `TRUE` or `FALSE` (9701);
  - `namespace namespace` and `function __autoload()` (9826).
- **Aliases.** An import's alias, and an item of a group import, may be any word Zend lexes as T_STRING: type names, `self`, `parent`. The parser rejected `use function X as int;`, `use const X as null;` and `use function Foo\{int, self};`. PHP compiles them, so these were false rejections on `main`. A class import bound to such a word gets Zend's "is a special class name" (9831).
- **Corpus.** A replay against the verdicts of run [48814986465](https://github.com/KaririCode-PHP/parser/actions/runs/48814986465), comparing `b3d534d` with `3e6499e`:

  | Target | Agree | Valid rejected | Invalid accepted | Zend's message on rejected |
  |---|---|---|---|---|
  | 8.6 | 42,898 → 42,916 | 6 → 6 | 37 → 19 | 705 → 727 of 911 |
  | 8.5 | 42,903 → 42,921 | 1 → 1 | 37 → 19 | 722 → 744 of 1,087 |
  | 8.4 | 42,901 → 42,919 | 1 → 1 | 39 → 21 | 722 → 744 of 1,285 |

  On each target, 18 sources move to Zend's error. Five sources rejected before (`use … as self`, `int`, `float`, `string`, `bool`) now get Zend's message. One message still differs from Zend's: the redeclared function's, which names no file.
- **Mutation.** Locally, on the changed lines: 148 mutants, 147 killed, 1 skipped on time, none escaped. The skipped mutant is the loop that collects the top-level functions. A first round left 10 escaped mutants. New tests closed them, and so did dropping an `ltrim` the parser makes redundant and making a set read its values.

Still open after #264: wave 3 (writes and calls, 16 sources), the internal function table (3), and `gh19719` on 8.4 (2), as classified above.

## 2. Acceptance obligations

- [ ] **P0-EVIDENCE** — maintain current ledger, README, QD, SPEC and traceability map; validate and merge documentation. Implementation and evidence reconciliation are not final approval.
- [ ] **P0-MUTATION** — reproduce and classify each meaningful surviving mutant with independent behavior oracles; justify individual equivalence only with reviewed evidence. No threshold reduction or blanket exclusions.
- [ ] **P0-STABILITY** — explain missing/extra identities, errors, timeouts and skips; reconcile strict evidence on the target revision. The independent pilot remains diagnostic.
- [ ] **P0-AST** — observe each NodeKind or prove alternative representation; validate children, traversal, spans, immutability and round-trip in the supported corpus.
- [ ] **P0-PHP85** — certify target PHP 8.4 and 8.5 against version-specific Zend and nikic fixtures; current 8.5 support remains partial.
- [x] **P0-PHP86** — normative feature inventory, version gates, syntax/AST/semantic/printer support and target-specific oracles. Closed on `fb518d4` by [#252](https://github.com/KaririCode-PHP/parser/pull/252) and conformance run [48924534068](https://github.com/KaririCode-PHP/parser/actions/runs/48924534068), against Zend 8.6.0's verdicts on 42,941 sources (2026-12-12 section). #249 had closed it on target delivery only. Cross-version gaps remain under P0-PHP85 and P0-AST; release certification remains separate.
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
