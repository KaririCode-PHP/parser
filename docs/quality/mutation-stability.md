# P0 mutation stability and acceptance evidence

The normal gate is `composer mutation` (also run by `composer check`).
It uses the pinned Infection 0.35.5, complete source directory, default
mutator profile, existing covering-test selection, 5-second timeout, two
workers and both 90% MSI thresholds. No mutant is excluded by this change.

Two workers is a conservative initial setting, not a measured optimum.
Compare runs of the same commit and toolchain before tuning it again.
The CI artifact includes runner CPU count/quota, memory limit and PHP
version alongside the existing mutation reports. Compare elapsed time,
generated/escaped/killed/error/timeout counts and both MSI metrics.

For an independent conservative score, after the normal run, archive
`build/infection/` outside that directory, then run:

```sh
composer mutation-strict
```

This keeps the same source, worker count and 90% thresholds, but counts
timed-out mutants as escaped (Infection's documented `--with-timeouts`).
It is an additional diagnostic, not a replacement for the normal CI gate.
The two commands share report paths and must not run concurrently.
Never use a filtered run or the best of repeated runs as full-suite
acceptance evidence.

Investigate remaining slow mutants by grouping the JSON report by source,
operator and outcome; distinguish process timeouts from mutations requiring
more time than configured. Reproduce representative cases with one worker,
then compare with two workers on the same revision. Confirm suspected
infinite loops using bounded/cancellation contracts, not by increasing the
timeout or ignoring operators. Record any suspected equivalent mutant with
its exact diff, proof of equivalence and reviewer decision. No exclusions
are authorized by this procedure.

Acceptance requires the full normal gate at 90% or above, security gates,
and review of strict-mode evidence and timeout instability. The strict
score may be lower; do not claim that it passed unless measured.

Reference: https://infection.github.io/guide/command-line-options.html

## Same-revision CI comparison

Use Actions → Mutation comparison → Run workflow on the reviewed branch.
It runs the existing normal and strict commands sequentially on one runner,
retains separate summaries, mutation JSON, debug reports, elapsed time and
exit codes, and records the exact revision and toolchain configuration.
Both commands retain the 90% thresholds. A failed normal step does not skip
the strict diagnostic; neither failure is suppressed. This manual workflow
supplements, but does not replace, mandatory CI. Compare results without
selecting the best run. If one invocation fails before producing a report,
classify it as missing evidence, not a valid score.

PR #87 recorded MSI 89.76% with 12,519 generated, 1,282 surviving and 154
process timeouts (run 46513501716); it predates the fixed two-worker setting.
PR #90 functional tests passed, but the fixed-worker scores remain pending.
