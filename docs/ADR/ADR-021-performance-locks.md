# ADR-021: Performance Locks

## Status

Accepted — PR #174; amended by #177 and #179.

## Date

2026-12-05

## Context

After ADR-020 the parser is the fastest complete pure-PHP parser in the
lanes measured without JIT: on three corpora and PHP 8.4, 8.5 and 8.6 it
takes 0.868 to 0.959 times the time of the fastest of nikic/php-parser
5.10.0, microsoft/tolerant-php-parser 0.1.2 and Phpactor's fork, which
was nikic/php-parser in every lane; with OPcache on PHP 8.4, 0.866 to
0.934. Under the tracing JIT it is not: 1.001 to 1.246 on PHP 8.4. The
margins are 4 to 13 %, and from #145 to #162 a series of changes, each
small, took the ratio on the nikic corpus from 0.953 to 1.147 before
anyone measured it again. Nothing in CI measured it.

Two facts shape a lock:

- Wall-clock time on shared runners varies from run to run more than the
  margins: rounds on the development sandbox varied by ±20 %, and
  benchmark harnesses report differences of 50 % on cloud CI. A gate on
  absolute times would fail at random; a ratio between engines timed in
  interleaved rounds of one job cancels most of the drift, not a slow
  moment during one engine's run.
- Valgrind counts the same instructions on every run of one PHP build,
  but instructions understate the time against nikic/php-parser: main
  ran 8 to 10 % fewer instructions than it and took 7 to 19 % more time
  (SPEC-004 §5.11). Instructions catch a change that makes this parser do
  more work; they do not prove it is faster than another parser.

### Prior Art

- Iai and its successors (Rust) benchmark with Cachegrind's instruction
  counts so that pull requests can be checked on cloud CI such as GitHub
  Actions, where wall-clock harnesses cannot.
- Turner-Trauring, "CI for performance: Reliable benchmarking in noisy
  environments": Cachegrind's instruction count as a single, low-noise
  number for CI, with its blind spots (memory latency, branch prediction).

## Decision

1. **Instruction gate** (`performance.yml`, job `instructions`, on PHP
   8.4): `tools/quality/performance-gate.py` runs
   `tools/quality/parser-instructions.php` under Valgrind Cachegrind for
   this parser and for nikic/php-parser, with OPcache and without JIT,
   and takes one steady pass of each (a run of a warm-up and two passes
   less a run of a warm-up and one). Per corpus, the ratio of the two may
   exceed the one in `tools/quality/performance-baseline.json` by at most
   1 %. The ratio, not the count, so that a new PHP patch release on the
   runner moves both sides.
2. The corpora do not change with the code: nikic/php-parser's `lib`
   (pinned by `composer.lock`), 19 Symfony components pinned by commit in
   `tools/quality/performance-corpus.json` (the versions of the
   toolchain's lock on 2026-12-05, fetched with git by
   `conformance-packages.py`) and the package's own `src` at `e66b353`,
   the revision ADR-020 measured. The toolchain's own vendor directory is
   no corpus: `kcode init` resolves it afresh on each runner and gave 358
   files where the development host had 360. The baseline records each
   corpus's digest (paths relative to its root and SHA-256 of each file);
   a different corpus fails the gate with a request to measure the
   baseline again from main.
3. The baseline changes only in a reviewed commit (`performance-gate.py
   update` writes it). The gate says when a ratio has improved by more
   than twice the tolerance, so the ratchet is tightened with the change
   that earned it.
4. **Competition** (job `competition`, PHP 8.4, 8.5 and 8.6, each plain,
   with OPcache, and with OPcache and the tracing JIT):
   `tools/quality/parser-competition.py` times the four parsers with
   `tools/quality/parser-benchmark.php`, one engine per process, five
   rounds whose order rotates, five samples each, pinned to one core,
   and keeps each engine's fastest sample. In the plain and OPcache lanes
   this parser must be the fastest on every corpus; a lane where it is
   not plays five rounds more before it fails. The JIT lanes are
   reported, not required, until the parser leads them.
5. Both run on pull requests that touch the source, the lock files or the
   tools, on every push to main and every tag, and weekly. Both tools have
   self-tests (`test-performance-gate.py`, `test-parser-competition.py`)
   that run first. (Changed by the amendment below: required at push, not
   run on pull requests.)

## Consequences

### Positive

- A change that makes the parser execute 1 % more instructions than
  nikic/php-parser's share allows fails its pull request, with the
  corpus and the size of the change.
- The claim of the README (fastest complete pure-PHP parser without JIT)
  is checked on every push to main, on CI hardware, against pinned
  competitor versions.

### Negative

- The instruction gate is blind to memory behaviour: a change that saves
  instructions and loses time to cache misses passes it. The competition
  is what sees that, with less precision.
- A competitor's release does not enter the competition until someone
  pins it; neither does a new corpus.
- About 3 minutes of runner time for the gate and nine jobs of about 2
  minutes for the competition on each pull request that touches `src`
  (measured on #174).
- Neither job is a required status check; the gate is required at push
  instead (amendment below).

## Amendment — Required at Push (2026-12-05)

The maintainer approved making the gate and the six plain and OPcache
lanes required status checks of main, and #176 made every job report on
every pull request so they could be. Then the decision changed: GitHub
Actions minutes are limited, jobs wait on the billing limit, and a
required check that cannot run blocks every merge. So:

1. The gate is required at push. `.githooks/pre-push` runs
   `tools/quality/pre-push.py`, which finds the commits a push sends
   (from the remote's old tip, or from the fork point with main for a new
   ref), and when they change the source, `composer.lock` or the
   performance tools, measures the pushed tree with `performance-gate.py`
   on the frozen corpora and refuses the push when the gate fails. It
   needs Valgrind and the baseline's PHP minor (`php8.4`, or `PERF_PHP`)
   and refuses the push without them. nikic/php-parser's counts are
   cached in `build/perf` under a digest of the PHP binary, the flags, the
   harness, nikic/php-parser's version and the corpus, so a push after the
   first measures this parser alone (93 s on two cores, on the push of
   #177). Each clone enables the hook once:
   `git config core.hooksPath .githooks`.
2. The `Performance` workflow no longer runs on pull requests. The gate
   runs on every push to main and tag; the competition, nine jobs, on
   tags, weekly and on request. Neither is a required status check.
3. The self-tests of the three tools run in the CI's gates job, so a pull
   request that changes them is still checked.

`git push --no-verify` skips the hook; it is the visible exception, not
the way to push a change that touches the measured paths.

## Amendment — Documentation Alone (2026-12-05)

A pull request that changed only documentation (#178) still ran the whole
CI, twelve jobs, and its merge ran CI and the instruction gate again on
main, though nothing they check had changed but the documentation. So:

1. `ci.yml`, on pushes and pull requests, and `performance.yml`, on
   pushes, ignore `docs/**` and the five root Markdown files
   (`CHANGELOG.md`, `CONTRIBUTING.md`, `README.md`, `SECURITY.md`,
   `UPGRADING.md`): a change to those alone runs neither workflow. A
   change that also touches another file runs both as before, and GitHub
   does not apply path filters to tags, so a release runs both.
2. What CI checks in those files is required at push instead. When every
   file a push changes is documentation, the hook runs, on the pushed
   tree, the conformance suite's documentation tests
   (`ArfaConformanceTest::documentation*`: the ADR layout, the compliance
   record, the sections of `SECURITY.md` and `CHANGELOG.md`, the cited
   Spec) and the secret scan, and refuses the push when they fail or when
   kcode is missing. A filter that matches no test fails. In a temporary
   worktree the clone's `.kcode` is linked, never provisioned from the
   pushed tree, and unlinked before the worktree is removed.
3. `test-pre-push.py` checks that the hook's `DOCUMENTATION` and the
   `paths-ignore` lists of both workflows are the same, and that the test
   filter names existing tests.

## Alternatives Considered

| Alternative | Reason not selected |
|---|---|
| A gate on wall-clock time | Fails at random on shared runners, or needs margins wider than the lead it protects |
| Instruction counts against a committed count | A new PHP patch release on the runner changes the count of both engines; the ratio cancels it |
| An A/B run against the pull request's base | Twice the Valgrind runs per pull request; the ratchet gives the same protection with a baseline in the repository |
| Requiring the JIT lanes now | The parser does not lead them (1.001 to 1.246 on PHP 8.4); a gate that always fails locks nothing |

## References

- ADR-020 (lazy span positions); SPEC-004 §5.11.
- [Iai](https://docs.rs/crate/iai/), one-shot benchmarking with Cachegrind.
- Itamar Turner-Trauring, [CI for performance: Reliable benchmarking in noisy environments](https://pythonspeed.com/articles/consistent-benchmarking-in-ci).
- Valgrind, Cachegrind manual.
