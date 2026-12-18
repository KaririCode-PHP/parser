# Mutation in CI: selective lane, distributed gate and manual reference audit

## Routine runs: what changed (ADR-017)

Pull requests and pushes mutate only the changed lines of the changed PHP
sources under `src`, on one runner, through `.github/workflows/mutation-selective.yml`.
`tools/quality/mutation-scope.py` chooses the scope of each run:

- pull request: changed lines against the branch it merges into;
- push: changed lines since the commit the push replaced;
- no PHP source changed: no mutation run;
- release tag, weekly schedule (Sunday 05:17 UTC), manual dispatch (default),
  a change to the mutation machinery, more than 40 changed source files, or
  no commit to diff against: the ten-shard gate below;
- manual dispatch can also ask for `changed`, `changed-files` (whole files)
  or `paths` (a list of source files) and a `mutation_base` to diff against.

`tools/quality/mutation-selective-guard.py` fails closed unless the pinned
configuration and Infection version ran, Infection exited with 0, the
reports reconcile, no mutant lies outside the selection, none is uncovered
or ignored, and normal and strict MSI and covered MSI reach 90 % on the
selection. The integration verdict requires exactly the lane the scope
chose. Every Sunday at 02:17 UTC the traced Mutation runtime pilot refreshes
the shard history the weekly full gate plans with.

Locally, through the devkit:

```bash
composer mutation-changed                                   # changed lines against origin/main
composer mutation -- --filter=src/Parser/WriteContext.php   # listed files
composer mutation                                           # everything
```

## Full runs: the distributed gate

The ten-shard measured-history gate runs on release tags, weekly, on manual
dispatch and when the scope sends a routine run to it. The integration verdict
fails closed on missing or unsuccessful mandatory checks. The slow full-population reference is explicitly manual-only, with no dependency on it in PR, push or tag acceptance. This is an intentional acceptance policy change requested by the maintainer; exact mutation identity/outcome equivalence to the old monolithic reference has not been established. Full reference and strict release certification remain available for separate audits. No mutator, timeout, coverage or MSI threshold changes.

Every Infection run of the workflows, this gate's shards included, first
runs `tools/quality/test-mutation-opcache.py`, then uses OPcache's file cache
for PHPUnit, tool and test code, never for `src/` or `build/`
([ADR-023](../ADR/ADR-023-compiled-code-cache-for-mutation-runs.md)): each
mutant process stops compiling that code again.

## Fast measured-history trial

Use the **Mutation runtime pilot** workflow on a reviewed branch. It runs fast
preflight, then four, six (default), eight or ten independent two-worker shards,
without running another full baseline. A deliberate push to
`diagnostic/mutation-efficiency-*` starts the same six-runner experiment.
By default it requires a validated measured-cost history; it fails rather than
quietly labeling a byte-weighted run a measured experiment. Trace collection
is off by default. Set trace=true only to refresh timing evidence. Choose
require_measured_history=false only to bootstrap a new profile without history.

Historical profiles are discovered from successful same-repository CI or pilot
runs on the branch or main. The initial bootstrap may reuse successful run
46678973850 (merged PR #123, commit 12e6852) when its artifact is unexpired and
its commit is an ancestor of the current revision. This avoids recollecting
12,752 measured mutant timings solely because the PR branch was deleted.
The profile is scheduling data only, not certification evidence.

## Full same-run identity investigation

Use CI manual dispatch with mutation_pilot=true when investigating identity
and outcome differences. This explicit experiment runs one full reference
and traced shards, then compares the reports in the same revision,
run, config and toolchain. Neither job blocks ordinary CI. No second two-worker baseline is started. Its
optional four-worker full benchmark is off by default. Raw event traces are
not uploaded. The compact profile, report digests and transition evidence are
retained. DevKit 1.4.0 supplies the verified PHAR; its evidence resources
are byte-identical to those of 1.3.1.

Run 46678973850 exposed one missing mutant in ConstantExpressionRules.php
(LogicalAndAllSubExprNegation) and 72 status differences. The missing
mutant comes from Infection 0.35.10 itself: `LogicalOr` and
`LogicalAndAllSubExprNegation` keep state across files, which Infection
lists in the file system's order
([record](mutation-undecided-record-4676ef0.md#6-reproducibility-of-the-gate)). Its four-shard trace
took 500.94 seconds; the traced full reference took 1835.01 seconds.
A prior untraced run took 479.91 and 1152.98 seconds respectively. These
observations are not controlled measurements of tracing overhead.
The independent trial explicitly reports reference_status=not_compared;
it cannot establish population equivalence across different runs.

## Mandatory anti-regression guard

The consumer guard verifies the complete tracked PHP source set, exact run and revision, pinned Infection configuration and version, ten nonoverlapping partitions (six until the ADR-017 amendment of 2026-12-03, eight until that of 2026-12-04), measured runtime history, all shard exits, reconciled global counts, normal and strict adapter MSI and covered MSI >=90%, mutation coverage 100%, no ignored mutants and >=90% actual test kills over the entire population. Critical mutation execution <=600 seconds; total shard execution <=3600 runner-seconds (2,400, then 3,000, until the two ADR-017 amendments of 2026-12-03; the second leaves room for the runners' speed). These are explicit additional acceptance gates, not adjusted Infection thresholds. The 333.628 second historical critical path remains the improvement target; the hard ceiling is ten minutes, not a promise for full CI. A failed guard must block CI. Source count can legitimately change; partition completeness is not mutant-identity parity. The monolithic reference is manual-only. The ordinary distributed guard remains mandatory regardless of reference availability. This policy accepts source partition completeness and validated global results for routine integration, not a claim of identical mutant populations or outcomes.

## Acceptance and preflight

The distributed guard is now the routine CI acceptance lane. Separate P0 release certification and investigation of population parity, outcome transitions and skipped mutants remain unresolved. No claim of integral certification is made.
Compare runner execution time, total runner-seconds, and end-to-end latency
separately. Keep historical artifacts under repository access controls.

Push ordinary candidates to `preflight/**` and require PHP 8.4 and 8.5 to
pass before opening a PR. Fast preflight validates syntax, style, PHPStan,
Psalm, complexity, all PHPUnit suites, security and evidence contracts; it
does not run Infection. The independent pilot and ordinary CI call this preflight before
starting their shards. Local developers can run the same pinned toolchain.

### Distributed worker environment

The ten source partitions run on standard GitHub-hosted Ubuntu 24.04
ARM64 workers. Planning, consolidation, the PHP compatibility matrix and
the parser instruction benchmarks retain their existing runners. Keep
the worker architecture with any timing comparison. The optional worker
benchmark still uses x64 and is not a controlled comparison of thread
counts against ARM64 shards.

Each partition starts a fresh PHP CLI per mutant. Load only the project
and toolchain modules, optimize Composer's class map and check both
installed dependency sets, PCOV, pcntl and OPcache before execution.
The original ten partitions, two Infection workers per runner, timeout,
coverage, source blacklist, quality thresholds and 600/4,500 second
limits still apply. A machine change cannot certify a different commit.

### PCOV lifetime in the ten partitions

Infection 0.35.10 asks the first PHPUnit process for XML coverage and
JUnit timings. It uses that map to select tests for each mutant. Those
later processes only need verdicts. The partition runner loads PCOV
with collection off by default. Infection passes `-d pcov.enabled=1`
to the initial run through its supported `initialTestsPhpOptions`.
Both settings are probed before execution. Other jobs keep their own
defaults. The runner still requires the extension, complete coverage
and zero ignored mutants.

The policy test removes just that option and compares the remaining
bytes to the previously approved configuration digest. The two workers,
five-second timeout, mutation set, suites, metrics and runtime budgets
remain fixed. Compare total worker seconds and the slowest partition
against the same source tree. A single pass cannot establish a stable
speedup on hosted runners.
