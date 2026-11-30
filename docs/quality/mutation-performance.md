# Mutation performance investigation

Pinned Infection 0.35.5 calculates the nominal mutation cost as the sum of distinct covering test-class timings. The runner skips the mutant if the nominal cost is greater than or equal to the configured timeout, even if an individual fast test might kill it. See the pinned [runner](https://github.com/infection/infection/blob/0.35.5/src/Process/Runner/MutationTestingRunner.php), [mutation](https://github.com/infection/infection/blob/0.35.5/src/Mutation/Mutation.php) and [time calculator](https://github.com/infection/infection/blob/0.35.5/src/TestFramework/Tracing/TestTotalTimeCalculator.php). The upstream [PR #3739](https://github.com/infection/infection/pull/3739) addresses this policy; its availability in a suitable pinned release and compatibility with the devkit must be established before any upgrade.

PR #94's report used PHP 8.4.28, four online CPUs, two workers and five seconds. It reported 1,029 skips and 83 timeouts. PR #95 (same configured workers and timeout) reported 1,093 skips and 85 timeouts. These counts do not prove slow production code or nontermination. Aggregate timing is a confirmed mechanism, not a proven attribution of each individual skip. JUnit timing is an approximation to internal nominal costs.

## Controlled experiment

A separate diagnostic workflow uses the same checkout, locked dependencies, pinned toolchain, runner, source/mutator set, two workers and strict timeout scoring for both trials. It changes only the configured process timeout (5 versus 15 seconds) in a temporary config; restores the original on exit. It captures coverage-instrumented JUnit timings, raw mutation reports, exit codes and elapsed/CPU/memory observations, and checks population sizes and config equality apart from timeout. It compares baseline skipped IDs against candidate residual text outcomes. Missing IDs are not classified as kills; inspect the full JSON artifacts.

This is not a replacement for composer check or its 90% MSI gates. Nonzero mutation exit codes are recorded so both trials can complete; missing or inconsistent reports fail the diagnostic job. No test exclusions, mutation filters, thresholds, concurrency changes or tool upgrades are applied. Run order and hosted-runner variation remain limitations; replicate before adopting a new timeout or tool release.

## Acceptance decision

Do not raise the mandatory timeout just to improve MSI. First compare the strict reports, confirm whether increased budget converts skips into actual kills or escapes, and inspect the slowest covering classes. If available, test the upstream fix in an explicitly pinned candidate toolchain on the same revision. Repeat and examine strict score, actual test-killed ratio, skips, errors and wall time. Adopt a change only with independent evidence and preserved coverage. The diagnostic workflow has not yet completed.
