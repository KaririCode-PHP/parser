# Undecided lexer mutants at 3e02107

**Status:** diagnostic record. No Infection outcome is reclassified and the release certification stays open.  
**Date:** 2026-12-09.  
**Revision:** `3e0210759a993a9de4332a16f340cfab87706a38` (merge of PR #202).  
**Toolchain:** PHP 8.4.28 with PCOV, PHPUnit 11.5.56, Infection 0.35.10, as pinned in `devkit.php`.  
**Evidence table:** [`mutation-undecided-lexer-3e02107.csv`](mutation-undecided-lexer-3e02107.csv), one row per mutant.

## 1. Question

The full gate of the merged candidate ([run 48414727003](https://github.com/KaririCode-PHP/parser/actions/runs/48414727003)) gave `src/Lexer/PhpLexer.php` (shard 1) 75 errors, 35 timeouts and 47 skipped mutants out of 1,139. The earlier replay ([run 48443400667](https://github.com/KaririCode-PHP/parser/actions/runs/48443400667), `tools/quality/mutation-replay.py`) ran the 110 errors and timeouts against `LexerProgressCertificationTest` alone, so it did not show what they do under the tests Infection selects. This record answers that question for all 157 mutants, skipped ones included.

## 2. What the gate reported

| Run | Mutants | Killed | Escaped | Errors | Syntax errors | Timeouts | Skipped | MSI / strict | Runner-seconds | Guard |
|---|---|---|---|---|---|---|---|---|---|---|
| [48414727003](https://github.com/KaririCode-PHP/parser/actions/runs/48414727003), `3e02107` | 21,571 | 19,869 | 1,325 | 112 | 8 | 53 | 204 | 93.80 % / 93.55 % | 3,704.7 | failed: aggregate above 3,600 |
| [48448278137](https://github.com/KaririCode-PHP/parser/actions/runs/48448278137), PR #204, same `src` | 21,571 | 19,863 | 1,337 | 131 | 8 | 55 | 177 | 93.75 % / 93.49 % | 3,570.6 | passed |

Every quality threshold passed in both runs; the first failed only the aggregate runtime budget. The source tree is the same in both. The counts that change between them are exactly the timing-dependent ones: skipped, errors, timeouts, and escaped.

## 3. How Infection 0.35.10 labels these outcomes

Read from the 0.35.10 sources:

- **Error**: the mutant process exited with a code above 100 (`TestFrameworkMutantExecutionResultFactory`, `PROCESS_MIN_ERROR_CODE = 100`). A PHP fatal error exits with 255.
- **Memory limit**: when PHP has no memory limit, `MemoryLimiter` runs each mutant with `-d memory_limit=` twice the memory of the initial test run. setup-php 2.37.2, which CI pins, sets `memory_limit=-1`, so the limiter applies (360M in the local run).
- **Test time**: each covering test is given the time of its whole test class from the JUnit report, and each class is counted once (`JUnitTestExecutionInfoAdder`, `TestTotalTimeCalculator`). This "nominal" time can far exceed what the covering test cases take, because a mutant runs only the test cases that cover its line.
- **Skipped**: a mutant is skipped without running when even its fastest covering class takes at least the timeout (`MutationTestingRunner::takingTooLong`). After a timeout, a mutant is skipped when its nominal time is at least the timeout and timed out otherwise (`isTimeoutExpected`).
- **MSI**: skipped mutants leave the denominator (`MetricsCalculator::getTestedMutantsCount`).
- `--id` takes a single value (`InputOption::VALUE_REQUIRED`, read as a string), although its help text says it can be repeated.

## 4. Method

1. A worktree at the CI path `/home/runner/work/parser/parser`: Infection derives a mutant's ID from the absolute file path, so the IDs match CI's.
2. A local Infection run of the shard with the orchestrator's options plus `--debug --log-verbosity=all`, which logs every mutant's ID and exact command.
3. The IDs of the 157 CI mutants: errors from the per-mutant configuration named in their process output, timeouts and skips from the text log. All 157 were found locally with the same line and mutator.
4. Each mutant's logged command (its own PHPUnit configuration, include interceptor, covering-test filter and memory limit) rerun with a 20-second deadline and stderr captured, after removing its result cache so `executionOrder="defects"` starts as it did in the original run.
5. The skipped mutants whose tests all passed: rerun through Infection with a 30-second timeout, one `--id` per run, reusing the recorded coverage (`--skip-initial-tests --coverage`).

The local shard run reproduces CI within the timing-dependent categories:

| Shard 1 | Killed | Escaped | Errors | Timeouts | Skipped | MSI | Seconds |
|---|---|---|---|---|---|---|---|
| CI, 4 vCPU runner, 2 threads | 943 | 39 | 75 | 35 | 47 | 96.43 % | 480 |
| Local, 2 vCPU, 2 threads | 939 | 39 | 74 | 35 | 52 | 96.41 % | 540 |

Of the 110 CI errors and timeouts, 102 keep their status locally; the other 8 move between error, timeout and skipped.

## 5. Results

| CI status | Count | Outcome with a 20 s deadline | Count | Duration |
|---|---|---|---|---|
| Error | 75 | memory limit reached | 73 | 1.8–6.1 s, median 3.1 s |
| | | compile-time fatal error (line 702, `Ternary`: unparenthesized nested ternary) | 1 | 0.2 s |
| | | still running at 20 s | 1 | — |
| Timeout | 35 | still running at 20 s | 31 | — |
| | | memory limit reached | 4 | 6.1–13.4 s |
| Skipped | 47 | still running at 20 s | 26 | — |
| | | memory limit reached | 2 | 1.8 and 6.5 s |
| | | **all covering tests pass** | **19** | 6.7–10.6 s |

The nominal times agree with Infection's rule: 0.07–5.24 s for the CI timeouts (the three above 5 s locally are three of the local skips) and 7.0–16.5 s for the CI skips. Infection with a 30-second timeout reports all 19 passing mutants as **escaped**.

What this shows:

- **Errors and timeouts are explained.** None of the 110 hides a passing mutant: 109 either reach the memory limit or are still running after 20 s, four times the timeout, and one does not compile. The 23 that passed `LexerProgressCertificationTest` in the earlier replay all reach the memory limit or the deadline under Infection's tests.
- **Skipped is not neutral.** 19 of the 47 skipped mutants survive the tests; the 5 s timeout hides them and the MSI leaves them out. The lexer has 58 surviving mutants, not 39. Counting them as escaped and the 28 non-terminating skips as timeouts would put the shard's MSI at 94.91 % instead of 96.43 %.
- **The label depends on test-class times, not on the mutant.** A non-terminating mutant is a timeout when its covering classes add up to less than 5 s and is skipped otherwise.

## 6. Runtime

Undecided mutants are the slowest outcomes: a timeout or a skip after execution costs the full 5 s, and a runaway allocation runs until the memory limit. With the CI counts and the local durations, shard 1 spent about 75 × 3.1 + 35 × 5 + 47 × 5 ≈ 640 thread-seconds on them, about 320 of its 480 seconds with two threads; this is an estimate. Over the whole gate, the 53 timeouts and 204 skips alone account for at most about 1,285 thread-seconds (some skips never run), against an overshoot of 104.7 runner-seconds in run 48414727003.

## 7. Open items

- Classify the other 157 skipped mutants of the gate (`PhpParser.php` 56, the AST shard 48 and others) and the 37 errors, 18 timeouts and 8 syntax errors outside the lexer with the same method.
- Triage the 19 lexer survivors, listed with `infection_30s=escaped` in the table: a test for each real gap, a recorded argument for each equivalent mutant.
- Decide, as maintainer, whether non-terminating mutants should keep ending at the memory limit or the timeout, the two slowest outcomes, or fail fast through a bounded-progress check that runs first. This is a test-design or production decision, not a threshold change.

## 8. Reproduction

```bash
git worktree add --detach /home/runner/work/parser/parser 3e0210759a993a9de4332a16f340cfab87706a38
cd /home/runner/work/parser/parser   # with vendor/ and .kcode/ installed
php .kcode/vendor/bin/infection --only-covering-test-cases --no-progress --show-mutations=0 \
  --threads=2 --debug --log-verbosity=all src/Lexer/PhpLexer.php
# then rerun the "$ ..." command logged for each ID in build/infection/infection.log
```

The CI evidence is the `shard-1` artifact of run 48414727003 (report SHA-256 `65e65bb529a7f99687b02f1e0e5fdbbcb8874a24e443429e2b879a0953229489`).
