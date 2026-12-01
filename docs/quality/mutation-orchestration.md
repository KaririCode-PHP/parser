# Distributed mutation pilot — independent diagnostic

Ordinary CI requires the six-shard measured-history performance and quality lane. It runs alongside the unchanged full-population reference during the parity qualification period. Do not claim the entire merge CI is under ten minutes while that reference remains mandatory. Ordinary CI now records the already-executed reference and compares it against the distributed reports from the same revision and run without trace overhead or a second full reference. The integration verdict fails closed if any mandatory lane or the comparison itself is missing or fails. Observed parity differences are recorded and prevent reference retirement; they do not override either mutation gate. Manual traced parity remains separate. The strict 5s versus 15s sequential benchmark is
manual only. No mutator, timeout, coverage or MSI acceptance threshold changes.

## Fast measured-history trial

Use the **Mutation runtime pilot** workflow on a reviewed branch. It runs fast
preflight, then four, six (default), or eight independent two-worker shards,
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
and outcome differences. This explicit experiment instruments the existing
full CI run and its shards, then compares the reports in the same revision,
run, config and toolchain. No second two-worker baseline is started. Its
optional four-worker full benchmark is off by default. Raw event traces are
not uploaded. The compact profile, report digests and transition evidence are
retained. DevKit 1.3.1 supplies the verified PHAR.

Run 46678973850 exposed one missing mutant in ConstantExpressionRules.php
(LogicalAndAllSubExprNegation) and 72 status differences. Its four-shard trace
took 500.94 seconds; the traced full reference took 1835.01 seconds.
A prior untraced run took 479.91 and 1152.98 seconds respectively. These
observations are not controlled measurements of tracing overhead.
The independent trial explicitly reports reference_status=not_compared;
it cannot establish population equivalence across different runs.

## Mandatory anti-regression guard

The consumer guard verifies the complete tracked PHP source set, exact run and revision, pinned Infection configuration and version, six nonoverlapping partitions, measured runtime history, all shard exits, reconciled global counts, normal and strict adapter MSI and covered MSI >=90%, mutation coverage 100%, no ignored mutants and >=90% actual test kills over the entire population. Critical mutation execution <=600 seconds; total shard execution <=2400 runner-seconds. These are explicit additional acceptance gates, not adjusted Infection thresholds. The 333.628 second historical critical path remains the improvement target; the hard ceiling is ten minutes, not a promise for full CI. A failed guard must block CI. Source count can legitimately change; partition completeness is not mutant-identity parity. The monolithic reference remains mandatory until same-revision full population and outcome evidence establishes equivalence and effective branch checks are reviewed. No switch or bypass is introduced.

## Acceptance and preflight

No diagnostic replaces mandatory CI or P0 certification. Require complete
population parity, explain outcome transitions and skipped mutants, and
demonstrate repeatable speedups before considering an acceptance change.
Compare runner execution time, total runner-seconds, and end-to-end latency
separately. Keep historical artifacts under repository access controls.

Push ordinary candidates to `preflight/**` and require PHP 8.4 and 8.5 to
pass before opening a PR. Fast preflight validates syntax, style, PHPStan,
Psalm, complexity, all PHPUnit suites, security and evidence contracts; it
does not run Infection. The independent pilot calls this preflight before
starting its shards. Local developers can run the same pinned toolchain.
