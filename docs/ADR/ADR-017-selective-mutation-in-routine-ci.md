# ADR-017: Selective Mutation in Routine CI

## Status

Accepted: PR #150, merge `0983804` (2026-12-03). Amended the same day for
the aggregate budget of the full gate and for the runners' speed, and on
2026-12-04 for the cost the full gate took on after #162 to #168 and for
ten shards (below).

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
  mutants on the hot files or a reviewed budget, a separate decision (see
  the amendment).

## Alternatives Considered

| Option | Why not |
|---|---|
| Keep the full gate on every run | Same cost for every change, at the limit (2,355 of 2,400 runner-seconds on #149) |
| Whole changed files for every pull request | More mutants of the same file are evaluated, at several times the cost for the hot files (`PhpParser.php` 925 mutants, `PrettyPrinter.php` 1,321); offered on manual dispatch |
| Shard the selective run | Not needed at the current sizes; large changes take the full gate |
| Raise the runtime limits | Hides cost growth instead of removing it; the amendment raises the aggregate budget once, by the maintainer's decision |
| Full gate on release tags only | Drift detected too late; the weekly run bounds it to a week |

## Amendment — aggregate budget of the full gate (2026-12-03)

The maintainer kept the 600-second critical path and raised the aggregate
budget of the full gate from 2,400 to 3,000 runner-seconds. The 2,400
seconds date from when the gate ran on every pull request and push; it
now runs weekly, on release tags, on dispatch and for changes to the
mutation machinery. The population grew from 12,752 mutants (run
46678973850) to 15,585 (#149), and the cost with it: 2,355 runner-seconds
on #149, 2,497 on `ebb80de`. 3,000 leaves about a fifth of headroom over the last
measurement, and a run above it still fails: cost growth still stops the
gate, at a level reviewed now instead of at every merge.

Lowering the cost is a separate track. In `ebb80de`'s six shards, each
Infection run spent 30 to 52 seconds on its own initial test run (238
runner-seconds of the 2,497) and the rest on mutants: about 0.2 s for each
mutant a test kills, process start included, and 5 s for each timeout.
Two ways remain open:

- Four Infection workers per runner instead of two, on the hosted runner's
  four CPUs. More workers per runner can turn slow kills into timeouts:
  before the gate fixed two workers, PR #87 recorded 154 process timeouts
  (run 46513501716). Four become the gate's count only with a measured run
  whose outcomes match two.
- One initial test run for all shards: the devkit's orchestrator would
  have to accept pre-built coverage.

### Measured after the decision

The same tree, two workers, measured twice within twenty minutes: 3,000.3
runner-seconds and a 701.5-second critical path on PR #152 (run
47136863336), 2,139.5 and 441.8 on `main` after its merge (run
47138975552). The hosted runners' speed varies that much between runs; the
budget has to leave room for it.

The pilot ran the same plan with four workers per runner (run
47136889278): 2,359.3 runner-seconds and a 547.1-second critical path, but
68 mutants that two workers killed came out skipped, and the run could not
be consolidated: the devkit (1.3.1) accepts only two-worker shard trials
(`aggregate_shards` checks each shard's manifest for two threads). The
worker input that #152 added is removed again; four workers need a devkit
change first, then a run whose outcomes match two.

Most of what made the slow runs slow was one test case. The projection
test of `NativeTokenStreamTest` compared the 10,753 tokens of
`write-context-cases.php` with `assertEquals()`, whose comparator is
quadratic in the number of objects: 31 of the 42 seconds of the unit and
integration suites. A mutant it covers that no faster test kills runs into
Infection's five-second timeout and comes out skipped, or timed out: 167
skipped and 24 timeouts on PR #152, 127 and 24 on `main`. The test now
compares one string per token, strictly, and the two suites take 6.5
seconds; Infection's initial test run, once 30 to 52 seconds per shard,
takes about 17. Mutants the time limit had skipped untested now run: on
three runs of #153's tree, 13 to 83 skipped, 52 to 66 timeouts, MSI 93.2
to 93.4 %.

### Eight shards

The fix did not settle the critical path. With the history refreshed by a
traced pilot on #153's branch (run 47149423095: 2,205.1 runner-seconds,
436.7 seconds on its slowest shard), #153's gate took 2,864.0
runner-seconds and 605.3 seconds (run 47145901571, attempt 2); with the
old history, 2,402.0 and 642.9 (attempt 1). Shards of equal measured
weight took 306 to 605 seconds in one run: the runners differ in speed,
so six shards put the critical path at the 600-second limit whenever a
slow runner takes one. The gate now runs eight shards. The mean shard is
a quarter shorter, and the two more initial test runs cost about 35
runner-seconds, under 2 % of the aggregate. The budgets stay as decided:
600 seconds for the slowest shard, 3,000 runner-seconds in all.

## Amendment — room for the runners' speed (2026-12-03)

The aggregate budget of the full gate goes from 3,000 to 3,600
runner-seconds; the slowest shard keeps its 600 seconds. After #155 the
maintainer was offered three ways to absorb the speed of the hosted
runners and delegated the choice; this is the one chosen.

The same tree took 2,139.5 and 3,000.3 runner-seconds in two runs twenty
minutes apart (runs 47138975552 and 47136863336). #153's tree, with the
slow projection test fixed, took 2,205.1, 2,402.0 and 2,864.0 on six
shards (runs 47149423095 and 47145901571, attempts 1 and 2) and 2,355.4
on eight (run 47155539930). The slowest run of a tree takes 30 to 40 %
more than the fastest. At 3,000, a slow set of runners fails a tree that a
fast set passes, and a gate that fails for its runners teaches its
readers to rerun it. 3,600 is a quarter more than the slowest run of the
current work (2,864.0), a fifth more than the slowest of the heavier work
before #153 (3,000.3), and half again today's median (about 2,380).

Cost growth still stops the gate, but later than at 3,000: up to half
again the median passes on fast runners, a quarter over today's slowest
on slow ones. The weekly runs record the aggregate; when it stays above
3,000, the budget and the cost deserve a review. The slowest shard is
unchanged at 600 seconds.

The first two full runs under the new budget, on one tree half an hour
apart, show the spread again: 2,405.1 runner-seconds and 396.7 seconds on
the slowest shard on #157 (run 47246319450), 2,806.1 and 543.1 on `main`
after its merge (run 47247936250), with 16,343 mutants and MSI 93.67 to
93.69 % (strict 93.35 to 93.37 %). The critical path now has the least
room: a run that takes its slowest shard past 600 seconds calls for more
shards, at about 17 runner-seconds of initial test run each.

| Alternative | Why not |
|---|---|
| Keep 3,000 and rerun a run that fails on slow runners | the gate fails for reasons outside the change, on release tags too, and every failure must be read to tell runner speed from cost growth |
| Stop the lexer's endless mutants before the five-second timeout | saves 5 to 8 % of the total against a spread of 30 to 40 %, and puts checks in the lexer's hot loops |

## Amendment — the cost after #162 to #168 (2026-12-04)

The first full gate after #161 ran on #169, which changes the docblocks of
277 sources. Every quality threshold passed (MSI 94.08 %, strict 93.85 %),
and both runtime limits failed: 4,099.8 runner-seconds and 720.7 seconds
on the slowest shard (run 47413196601). #161's tree had taken 2,592.6 and
426.3 (run 47329999222).

- The shard plan still used the history of the traced run of 2026-12-03
  (run 47097788330), which has none of the sources #165 to #167 added: the
  eight shards took 383 to 721 seconds.
- The population grew from 16,580 to 19,688 mutants (+19 %), and each
  mutant cost a third more. PHPUnit's own time for the tests the mutants
  ran went from 1,606 to 2,569 seconds.

Two changes of #165 to #167 make a mutant run more tests. Every type
check now links its classes (ADR-018), so every test that type-checks a
class covers the linker, and Infection runs a mutant's covering test
classes fastest first: `InheritanceTest`, the class that checks the
linking, comes last (3.4 seconds in the coverage run). Killed mutants of
`UserClasses.php` ran up to 826 tests, 1.7 seconds, before it killed them.
And four fixture-driven classes held 2,119 one-case data sets
(`WriteContextTest` 986, `InheritanceTest` 487, `DeprecationTest` 427,
`DefaultValueTest` 219). PHPUnit builds every data set of a class before it
runs one, and Infection starts PHPUnit once per mutant with every class
that covers the mutated line: `InheritanceTest` covers 5,954 mutants,
`DeprecationTest` 4,838.

The four classes now check their cases in batches of 8
(`InheritanceTest`, `DefaultValueTest`, whose cases cost the most) or 16
(`tests/CaseBatches.php`). Each case is checked as before, and a batch
reports every case of it that fails, by its fixture key, with what was
expected and what came out. The unit and integration suites hold 3,463
tests instead of 5,329. A mutant that one case covers builds an eighth
or a sixteenth of the data sets and runs its case's whole batch.

Measured locally with the pinned configuration, two workers and the
coverage reused: the 705 mutants of `WriteContext.php`, `Variance.php` and
`LiteralRules.php` took 136 seconds before and 111 after (−18 %), the 638
of `Deprecations.php` and `UserClasses.php` 170.8 and 126.2 (−26 %). The
same mutants were killed and escaped, except three that the five-second
limit had skipped and that now run: two killed, one escaped.

| Alternative | Why not |
|---|---|
| Raise the budgets again | the cost grew from tests a mutant should not pay to build or run; the budgets stay as decided |
| Run only a sample of each fixture | weakens what the fixtures check against Zend |
| One data set per fixture | a mutant one case covers would run every case of the fixture |

### Measured after the change

#169's gate passed once it included this change: 2,933.2 runner-seconds
and 508.0 seconds on the slowest shard, 19,688 mutants, MSI 94.05 %
(strict 93.81 %), with 111 mutants skipped instead of 218 (run
47427869981). Its merge on `main` took 3,370.4 runner-seconds and failed
the critical path at 803.5 seconds (run 47430600038, attempt 1): the same
shard of the same plan, built on the history of 2026-12-03, took 13
minutes 23 seconds on a runner whose initial test run took 33.6 seconds,
against 8 minutes 27 seconds and 18.5 seconds on #169. A traced pilot on
`main` refreshed the history (run 47433275991), and the third attempt
passed: 3,105.0 runner-seconds and 590.4 seconds, MSI 94.07 % (strict
93.90 %). The second attempt still planned with the old history: GitHub
listed the finished pilot among the successful runs only about forty
minutes later.

The aggregate now has room (3,105.0 of 3,600); the critical path has
almost none (590.4 of 600), and one slow runner fails it, as this
amendment's first run on `main` did. More shards, as the amendment on the
runners' speed foresaw, are a separate decision.

## Amendment — ten shards (2026-12-04)

The full gate runs ten shards instead of eight; the budgets do not change:
600 seconds for the slowest shard, 3,600 runner-seconds in all. The
maintainer chose ten among ten, twelve or eight.

On `main` after #169 the slowest of eight shards took 590.4 seconds with a
fresh history and 803.5 with the history of the day before. Runners differ
in speed by up to two thirds: the same shard of the same plan took 8
minutes 27 seconds on #169 and 13 minutes 23 seconds on `main`. Ten shards
bring the mean shard from about 390 seconds to about 310 on the 3,105.0
runner-seconds of that run, room for one slow runner. Each added shard
runs the initial tests once more, about 20 runner-seconds. `PhpParser.php`
is one shard by itself (326.2 seconds on that run), so twelve shards would
add two initial test runs for little: its shard would set the critical path.

The guard (`tools/quality/mutation-runtime-guard.py`) now requires ten
shards, the plan step accepts ten, the shard matrix runs ten at once, and
the pilot and the manual diagnostic offer ten. The guard's unit test pins
the count, the parallelism and the plan step's accepted counts.

| Alternative | Why not |
|---|---|
| Twelve shards | `PhpParser.php` alone sets the floor of the critical path; two more initial test runs for a smaller gain |
| Keep eight and rerun when a slow runner fails it | the gate fails for its runners, on release tags too |

## Amendment — the test names of E-091 (2026-12-18)

The aggregate budget of the full gate goes from 3,600 to 4,500
runner-seconds; the slowest shard keeps its 600 seconds. The maintainer
chose 4,500 among 4,500, 4,000, keeping 3,600 and publishing with the
guard failed, and keeping it and stopping (#271).

Specification 4.8.1 names a test by its behaviour, without the `test`
prefix (§19.8, E-091), and 5.0.0 renames 1,595 test methods. Every full
gate of #271 met every quality threshold (24,168 to 24,176 mutants, MSI
96.63 to 96.70 %) and failed the aggregate: 3,762.0, 3,740.0, 3,709.0,
3,624.0 and 3,707.0 runner-seconds (runs 50318536216, 50323710955,
50327302312, 50332218514 and 50335451809). The last full gate of `main`,
on `81fa130`, took 3,411.4 (run 49886787807).

The runners were not slower. The ten initial test runs took 466 seconds
in all on `main` and 486 on #271's last run; the mutants took 2,943 and
3,219 (+9.4 %). Infection runs a mutant with a `--filter` of its covering
tests, `Class::method` alternatives; past 30,000 characters it drops the
data-set keys, then the class names (`FilterBuilder`, `PCRE_LIMIT`). The
mutants of the semantic engine reach that last level:
`ControlFlowBuilder::build()` has 470 covering tests. On `main` every
alternative began with `test`, a literal PCRE looks for before it tries
an alternative; the renamed tests begin with any letter, so PHPUnit's
name filter tries the whole alternation at almost every position of the
name of every test it loads. The same mutant, killed by its first test,
took 51 to 70 milliseconds on `main` and 171 to 235 on #271, with the
same configuration and the filter Infection builds (local runs, PHP
8.4.28); the 245 mutants of `ControlFlowBuilder.php` took 33.4 seconds of
PHPUnit time on `main` and 39.9 on #271, in the same test order.

The critical path is a separate matter. The move of §31 left the history
of the plan without the new paths, and the slowest shard took 675 to 698
seconds; a traced pilot on #271's branch (run 50324108876) refreshed the
history, and the slowest shard took 443 to 455 seconds after it.

4,500 is a fifth more than the slowest of #271's runs and a third more
than `main`'s last; cost growth still stops the gate, later.

| Alternative | Why not |
|---|---|
| Keep 3,600 | Every run with the renamed tests fails it, at full quality |
| Keep the `test` prefix | Specification 4.8.1 §19.8 names tests without it |
| Run mutants without `--only-covering-test-cases` | The 245 mutants of `ControlFlowBuilder.php` took 106.6 seconds of PHPUnit time instead of 39.9 |
| Anchor the method-name filter | Infection's code, not this repository's |

## References

- Infection 0.35.10: `--git-diff-filter`, `--git-diff-base`, `--filter` and
  `--ignore-msi-with-no-mutations` (source filter options); a git filter
  mutates only changed lines (`GitDiffSourceLineMatcher`), and a filtered
  run that finds no source ends successfully.
- [Distributed mutation acceptance](../quality/mutation-orchestration.md),
  `tools/quality/mutation-runtime-guard.py`.
- CI runs 47057354541 (attempt 4, critical path 737 s), 47100374975 (#149,
  2,355 runner-seconds), 47106433136 (`ebb80de`, 2,497 runner-seconds) and
  47097788330 (traced pilot that refreshed the history); 47136863336 (#152,
  two workers), 47136889278 (pilot, four workers), 47138975552 (`main`
  after #152), 47149423095 (traced pilot on #153's branch) and 47145901571
  (#153, attempts 1 and 2); 47329999222 (#161's tree, 16,580 mutants) and
  47413196601 (#169, 19,688 mutants); 47427869981 (#169 after #170),
  47430600038 (`main` after #169, attempts 1 to 3) and 47433275991 (traced
  pilot on `main`).
- Infection 0.35.10: `MutationTestingRunner::takingTooLong()` and
  `TestFrameworkMutantExecutionResultFactory::isTimeoutExpected()` (a mutant
  whose covering tests take the timeout or longer is skipped).
- ADR-010 (quality gates through the devkit).
