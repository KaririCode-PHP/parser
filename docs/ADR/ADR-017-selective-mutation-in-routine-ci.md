# ADR-017: Selective Mutation in Routine CI

## Status

Proposed — pending review in the pull request that introduces it.

## Date

2026-12-03

## Context

Every pull request and every push to a CI branch ran the six-shard
mutation gate over the whole of `src`: about 15,600 mutants on six
two-thread runners, whatever the change. A pull request that changed only
documentation paid the same as one that rewrote the parser.

The gate also guards its own runtime: the slowest shard may take 600
seconds and the six together 2,400 runner-seconds. Both limits are reached.
PR #149 used 2,355 of the 2,400 runner-seconds, and main `ebb80de`, which
merged it, failed the aggregate at 2,497. Main `d7b82e4` failed the
600-second limit at 737 seconds because the shard plan still weighted
`NativeTokenStream.php` as it was before #148 grew it: routine runs never
refresh the runtime history the plan uses. Every quality threshold passed
in both failures.

The cost follows the population, not the change. The changed lines of
#149's ten source files hold 884 mutants; mutating them on one two-thread
runner took about five minutes locally, where the full population took
2,355 runner-seconds on six runners in #149's CI.

Infection 0.35.10, pinned by the devkit, can restrict a run to the changed
lines of the changed files (`--git-diff-filter` with `--git-diff-base`:
any git filter applies its changed-line matcher) or to listed files
(`--filter`), with the same configuration.

## Decision

A scope step, `tools/quality/mutation-scope.py`, decides the mutation of
each CI run:

| Run | Mutation |
|---|---|
| Pull request | Changed lines of the changed PHP sources, against the branch the pull request merges into (the first parent of GitHub's test merge) |
| Push to a CI branch | Changed lines since the commit the push replaced |
| No PHP source under `src` changed (documentation, tests, tools) | None |
| Release tag, weekly schedule (Sunday 05:17 UTC) | Six-shard full gate |
| Routine run touching the mutation machinery, more than 40 source files, or with no commit to diff against | Six-shard full gate |
| Manual dispatch | Full gate (default), changed lines, whole changed files, or listed source files |

The mutation machinery is what decides which mutants exist, how they run
or how the full gate judges them: `infection.json5`, `phpunit.xml.dist`,
`devkit.php`, `composer.lock`, the six-shard workflow and its guard. A change
to any of them gets the full gate. The selective lane's own files (its
workflow, the scope and guard scripts, the wiring in `ci.yml`) are checked
by their unit tests, which also pin that wiring.

The selective lane, `mutation-selective.yml`, runs Infection through the
devkit on one runner with the pinned configuration and
`--ignore-msi-with-no-mutations`, so a selection without mutable code
passes. Its guard, `tools/quality/mutation-selective-guard.py`, fails
closed unless the configuration hash and Infection version are the pinned
ones, Infection exited with 0, its report and summary reconcile, no mutant
lies outside the selection, no mutant is uncovered or ignored, and the
normal and strict MSI and covered-code MSI of the selection reach 90 %.
Time-skipped mutants leave the population, as in the full gate. The share
of mutants killed by tests is reported, not enforced: on a small
population one error or skip moves it by whole percentage points; the full
gate enforces it. A run that finds no changed line to mutate (a change
that only deletes lines) passes with an empty population.

The full gate is unchanged: same plan, shards, thresholds and runtime
limits. The Mutation runtime pilot runs traced every Sunday at 02:17 UTC,
without enforcement, so the weekly full gate plans with a fresh history.
The integration verdict requires exactly the lane the scope chose, and
that the other did not run.

Locally, `composer mutation-changed` mutates the changed lines against
`origin/main`, `composer mutation -- --filter=src/A.php,src/B.php` the
listed files, and `composer mutation` everything.

## Consequences

### Positive

- A change pays for its own mutants: documentation and test changes run
  none, a typical pull request one runner for a few minutes.
- The runtime limits stop constraining ordinary work; they still guard
  the full gate, which keeps release certification and drift detection.
- Thresholds, configuration and toolchain are those of the full gate; the
  guard pins the configuration hash and the Infection version.
- The weekly traced pilot keeps the shard plan current, so a stale history
  no longer fails the full gate after a file grows.

### Negative

- Between full runs, a change can lower the detection of code it did not
  touch: a removed or weakened test lets mutants of unchanged lines escape,
  and a change can make a mutant elsewhere survive. The weekly and release
  full runs catch both, up to a week later.
- Changed lines leave out the mutants of unchanged lines in a changed file
  whose outcome the change affects; a manual run on whole changed files
  covers them.
- The selective lane has no runtime limit; the job's 45-minute timeout
  bounds it, and changes to more than 40 source files take the full gate.
- A small selection is strict: one escaped mutant among ten fails the 90 %
  threshold. That strictness applies to the changed code only.
- Mutants whose fastest covering test class runs past the 5-second timeout
  are skipped in both lanes; neither evaluates them.
- This decision changes how often the full gate runs, not what it costs:
  15,585 mutants take 2,355 to 2,497 runner-seconds, at or over the
  2,400-second budget. Most of it is mutants killed by tests (about 0.2 s
  each, process start included); timeouts and time-skipped mutants add
  about 12 %. Keeping the weekly and release runs green needs cheaper
  mutants on the hot files or a reviewed budget, a separate decision.

## Alternatives Considered

| Option | Why not |
|---|---|
| Keep the full gate on every run | Same cost for every change, at the limit (2,355 of 2,400 runner-seconds on #149) |
| Whole changed files for every pull request | More mutants of the same file are evaluated, at several times the cost for the hot files (`PhpParser.php` 925 mutants, `PrettyPrinter.php` 1,321); offered on manual dispatch |
| Shard the selective run | Not needed at the current sizes; large changes take the full gate |
| Raise the runtime limits | Hides cost growth instead of removing it |
| Full gate on release tags only | Drift detected too late; the weekly run bounds it to a week |

## References

- Infection 0.35.10: `--git-diff-filter`, `--git-diff-base`, `--filter` and
  `--ignore-msi-with-no-mutations` (source filter options); a git filter
  mutates only changed lines (`GitDiffSourceLineMatcher`), and a filtered
  run that finds no source ends successfully.
- [Distributed mutation acceptance](../quality/mutation-orchestration.md),
  `tools/quality/mutation-runtime-guard.py`.
- CI runs 47057354541 (attempt 4, critical path 737 s), 47100374975 (#149,
  2,355 runner-seconds), 47106433136 (`ebb80de`, 2,497 runner-seconds) and
  47097788330 (traced pilot that refreshed the history).
- ADR-010 (quality gates through the devkit).
