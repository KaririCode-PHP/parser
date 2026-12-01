# Distributed mutation pilot — independent diagnostic

The mandatory CI runs exactly one full-population Infection command. Ordinary
pull requests, pushes and CI reruns do not instrument the reference or launch
distributed diagnostics. The strict 5s versus 15s sequential benchmark is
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
