# ADR-023: Compiled-Code Cache for Mutation Runs

## Status

Accepted: PR #210, 2026-12-10. Campaign isolation: PR #212, 2026-12-10.

## Date

2026-12-10

## Context

The full gate failed on `main` `4676ef0` (run 48505268242) on its runtime
alone: 3,939.1 runner-seconds against the 3,600 of the guard, with every
quality threshold met (21,555 mutants, MSI 93.87 %, strict 93.75 %). The
tree differed from #204's, which passed with 3,570.6 (run 48448278137),
by tests and one lexer simplification.

The runners decided the difference. The same escaped mutant runs the same
tests in both runs, so the time PHPUnit reports for it compares the two
machines: the runners of shards 0, 4, 5 and 6 on `main` were 1.5 to 2.1
times slower than #204's; #204's shard 7 ran 1.7 times slower than
`main`'s. Taking each shard at the fastest speed seen across three full
runs (3e02107, #204, `main`), the campaign costs about 3,150
runner-seconds. ADR-017 measured the same spread, which the
3,600-second budget was set to absorb; a tenth of the budget is no
longer enough room.

Most of the cost is not testing. In the shards of `main`, the tests
PHPUnit timed took 2,614 of the 7,878 thread-seconds; timeouts and
time-skipped mutants about 1,100; the rest, about 0.2 s for each of the
21,334 mutant processes, went to starting PHP and PHPUnit and building
the suite. Measured on 25 `PhpParser.php` mutants, a process took a
median 0.32 s: 0.07 s to start PHP and PHPUnit with an empty suite, 0.18 s
more to load the covering test files (12 to 73 of them) and build their
data sets, 0.07 s of tests. Every process compiles PHPUnit, Infection's
interceptor, the tools and every covering test file again: the CLI keeps
no compiled code between processes.

OPcache can keep it in a file cache. The hazard is the code under test:
Infection runs a mutant by opening the mutant's code when PHP includes
the original path, through a stream wrapper for `file://`. A cache keyed
by path and timestamp then serves one process the code another compiled:
in a scratch tree, a second mutant process ran the first mutant's code.

## Decision

Every mutation run enables OPcache's file cache through
`tools/quality/mutation-opcache.sh`, which prints the environment, and
`tools/quality/php/mutation-opcache.ini`, which the environment adds to
PHP's scan directory:

| Setting | Value | Why |
|---|---|---|
| `opcache.enable_cli` | 1 | the CLI caches |
| `opcache.file_cache`, `opcache.file_cache_only` | a directory under `$RUNNER_TEMP`, 1 | processes share the cache through files; no shared memory |
| `opcache.blacklist_filename` | `src/*` and `build/*` of the checkout | the code under test and Infection's per-mutant files are never cached |
| `opcache.optimization_level` | 0 | cached code is the compiler's output |

Each workflow step that runs Infection first runs
`tools/quality/test-mutation-opcache.py`, then evaluates the script's
output: the ten-shard gate and its four-worker benchmark, the selective
lane, the manual full reference of `ci.yml`, the comparison, performance,
population and timeout workflows. The test fails closed: in a scratch
tree laid out like the repository, with an interceptor of Infection's
kind, each process must run the variant its interceptor serves, test code
must reach the cache, and nothing under `src/` or `build/` may. With an
empty blacklist it fails: the second process runs the first variant.

The script and the ini join the mutation machinery of
`tools/quality/mutation-scope.py`: a change to either gets the full gate.
Thresholds, the timeout, the two workers, the shards and both runtime
limits are unchanged.

### Campaign isolation follow-up

The cache and blacklist are private to one invocation of `mutation-opcache.sh`,
using a fresh directory created atomically under `$RUNNER_TEMP` (or `$TMPDIR`).
All workers of that invocation inherit the same environment and still share its
compiled test code. Independent invocations never overwrite each other's
blacklist, even for the same checkout. The checkout root is resolved physically
before generating its blacklist. The regression prepares four concurrent
campaigns in a shared temporary directory and checks the original campaign's
blacklist and cache after the others have started.

On a local machine, after all PHP processes of a campaign have exited, the
caller may remove its private directory (`${MUTATION_OPCACHE_DIR%/cache}`).
GitHub-hosted runner temporary directories are discarded with the runner.
No change to mutation timeouts, worker counts, scope or the runtime guard.

## Consequences

### Positive

- Shard 4 of the plan on `4676ef0`, locally with two workers: 417.9 s
  without the cache, 332.2 s with it (-20.5 %). 3,548 mutants had the same
  outcome and, when they escaped, the same number of tests.
- The cache shortens what does not test, so more mutants finish inside
  the five-second timeout instead of being skipped after it.
- The guard is checked on the runner that uses it, in every run.

### Negative

- Three escaped mutants of `ResourceBudget.php`, whose covering tests take
  about five seconds, came out skipped in the cached run, as on CI's slow
  runners: outcomes near the timeout still depend on the machine.
- A mutation run now depends on PHP's OPcache extension and on the
  scratch-tree test; a runner without OPcache fails the step instead of
  running uncached.
- Local runs through `composer mutation` stay uncached unless the
  developer evaluates the script's `--export` output first.

## Alternatives Considered

| Option | Why not |
|---|---|
| Raise the 3,600-second budget | the cost did not grow; the room for the runners did not suffice |
| Four Infection workers per runner | rejected by ADR-017's amendment until outcomes match two workers; the devkit consolidates two-worker shards only |
| One initial test run for all shards | needs the devkit's orchestrator to accept pre-built coverage |
| Cache everything, `src/` included | a second mutant process ran the first mutant's code |
| `opcache.validate_timestamps` alone | two mutants written in the same second have the same timestamp |

## References

- Infection 0.35.10: `ParallelProcessRunner` (one PHP process per mutant),
  the include interceptor (infection/include-interceptor 1.0.0).
- PHP manual: OPcache runtime configuration (`opcache.file_cache`,
  `opcache.file_cache_only`, `opcache.blacklist_filename`,
  `opcache.file_update_protection`).
- CI runs 48414727003 (3e02107), 48448278137 (#204) and 48505268242
  (`main` `4676ef0`).
- ADR-017 (selective mutation, runtime budgets and their amendments).
