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
