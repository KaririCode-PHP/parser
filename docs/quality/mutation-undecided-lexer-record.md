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

## 6. Triage of the 19 survivors

Each surviving mutant was lexed against the original on 410 inputs (edge cases, the construct fixtures and every file under `src`), in three modes: unbudgeted, budgeted with the checkpoints counted, and through `fragment()`. Six change the output; [`MutationLexerEdgeInputsTest`](../../tests/Integration/MutationLexerEdgeInputsTest.php) asserts those inputs against `token_get_all()` and fails on each of the six, in 14 ms for its 12 tests. The other 13 gave identical tokens, diagnostics, checkpoint counts, warnings and exceptions on every input, for the reasons below.

| Line | Mutator | Change | Verdict | Reason |
|---|---|---|---|---|
| 280 | LessThanOrEqualTo | `<= 'z'` → `< 'z'` | test gap, killed | A name that starts with `z` |
| 280 | GreaterThanOrEqualTo | `>= "\x80"` → `> "\x80"` | test gap, killed | A name that starts with the byte 0x80 |
| 347 | DecrementInteger, Plus, LessThan | bound before reading the byte after `/` | test gap, killed | A slash as the last byte: the mutants read past the source and PHP warns |
| 499 | FalseValue | `consumeNameBytes(false)` → `(true)` | test gap, killed | `$a\b`: the variable would take the backslash |
| 163 | DecrementInteger | `nextCheckpoint = 0` → `-1` | equivalent | No offset is negative, so both values force the first checkpoint |
| 164 | DecrementInteger, IncrementInteger | `stepsUntilCheckpoint = 2048` → `2047`, `2049` | equivalent | Dead store: the first checkpoint, forced by `nextCheckpoint = 0`, resets the counter before `--stepsUntilCheckpoint` is evaluated |
| 167 | DecrementInteger | `haltIn = -1` → `-2` | equivalent | `haltIn` is only compared with 0 and tested for `> 0` |
| 325 | LogicalAnd | `$char === '<' && …` → `\|\|` | equivalent | `substr(…, 3) === '<<<'` implies `$char === '<'`; with `\|\|`, `scanHeredoc()` also runs for a lone `<` and returns null without side effects |
| 435 | GreaterThanOrEqualTo | `offset >= length` → `>` | equivalent | At the end of the source `strpos()` returns false, no token is built and no tag follows: a redundant early return |
| 515 | Concat | mask `NAME_BYTES . '\\'` → `'\\' . NAME_BYTES` | equivalent | `strspn()` reads its mask as a set |
| 520 | ReturnRemoval | `return` after the unbudgeted path | equivalent | The budgeted scanner then starts at the first byte that is not a name byte and consumes nothing |
| 675 | DecrementInteger, Plus | `offset + 5 <= length` → `+ 4`, `- 5` | equivalent | `substr()` past the end returns a shorter string, never `(set)`: the guard is redundant |
| 1414 | MatchArmRemoval | `'\\' => Backslash` removed | equivalent | Unreachable: `scanPhp()` sends every backslash to the name scanner (line 280) first |
| 1533 | GreaterThan | `haltIn > 0` → `>= 0` | equivalent | `tok()` sees `haltIn === 0` only for the halted data and the EOF token, after the scan loop and the check on line 404 |
| 1541 | AssignCoalesce | `??=` → `=` | equivalent | `overPacked()` clones the template, so a new template per token only allocates more |

Infection confirms it on the same machine: with the test, the shard gives 946 killed (939 before), 39 escaped, 72 errors, 37 timeouts and 45 skipped (52 before). The six are killed. The 13 equivalents stay skipped: their covering tests pass, but take longer than 5 s.

Six of the 13 equivalents come from code that does nothing and could go without changing behavior: the dead store on line 164 (two mutants), the early return on line 435, the guard on line 675 (two) and the unreachable arm on line 1414. Removing them changes `src/`, so it went through the instruction gate (ADR-021) in a change of its own, [#206](https://github.com/KaririCode-PHP/parser/pull/206): identical output on the same inputs, 1,127 mutants instead of 1,139, no mutant newly escaped, steady instructions down by less than 0.003 %. The other seven are fast paths (lines 325 and 520), sentinel values whose alternatives behave the same (lines 163, 167 and 1533), a cache (line 1541) and a mask order (line 515); they stay, recorded here as equivalent.

## 7. Runtime

Undecided mutants are the slowest outcomes: a timeout or a skip after execution costs the full 5 s, and a runaway allocation runs until the memory limit. With the CI counts and the local durations, shard 1 spent about 75 × 3.1 + 35 × 5 + 47 × 5 ≈ 640 thread-seconds on them, about 320 of its 480 seconds with two threads; this is an estimate. Over the whole gate, the 53 timeouts and 204 skips alone account for at most about 1,285 thread-seconds (some skips never run), against an overshoot of 104.7 runner-seconds in run 48414727003.

### Non-terminating mutants end by assertion ([#207](https://github.com/KaririCode-PHP/parser/pull/207))

The maintainer chose a bounded-progress check that runs first over a progress guard in the lexer's loop. `LexerProgressCertificationTest` already specifies the behaviour, but it ranks about 140th of 210 classes by time, and Infection 0.35.10 runs the single fastest covering class first and the others in coverage order (`TestLocationBucketSorter`, `TestRunOrderResolver`). #207 adds `LexerTerminationSentinelTest`, one short source and one assertion, among the five fastest classes, and `LexerTerminationPathsTest` for the other scanners. On the same machine, with this record's test present in both runs, the lexer shard goes from 946 to 1,041 killed, 72 to 19 errors, 37 to 11 timeouts and 45 to 33 skipped, in 354 s instead of 536. Of the 137 non-terminating mutants, 97 are now killed by an assertion; most of the other 40 loop inside unbudgeted fast paths without yielding a token, where no deterministic test can stop them.

## 8. Open items

- Classify the other 157 skipped mutants of the gate (`PhpParser.php` 56, the AST shard 48 and others) and the 37 errors, 18 timeouts and 8 syntax errors outside the lexer with the same method.

## 9. Reproduction

```bash
git worktree add --detach /home/runner/work/parser/parser 3e0210759a993a9de4332a16f340cfab87706a38
cd /home/runner/work/parser/parser   # with vendor/ and .kcode/ installed
php .kcode/vendor/bin/infection --only-covering-test-cases --no-progress --show-mutations=0 \
  --threads=2 --debug --log-verbosity=all src/Lexer/PhpLexer.php
# then rerun the "$ ..." command logged for each ID in build/infection/infection.log
```

The CI evidence is the `shard-1` artifact of run 48414727003 (report SHA-256 `65e65bb529a7f99687b02f1e0e5fdbbcb8874a24e443429e2b879a0953229489`).
