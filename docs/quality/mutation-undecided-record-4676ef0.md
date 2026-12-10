# Undecided mutants of the full gate at main 4676ef0

**Status:** diagnostic record. No Infection outcome is reclassified; each
mutant's own run decides it in every gate.  
**Date:** 2026-12-10.  
**Revision:** `4676ef09919021a9969cb2f02d4530113d2ef457` (merge of #204, after #205 to #207).  
**Toolchain:** PHP 8.4.28 with PCOV, PHPUnit 11.5.56, Infection 0.35.10, as pinned in `devkit.php`.  
**Evidence table:** [`mutation-undecided-4676ef0.csv`](mutation-undecided-4676ef0.csv), one row per mutant.  
**Earlier record:** [undecided lexer mutants at 3e02107](mutation-undecided-lexer-record.md).

## 1. Question

The full gate of `main` after #204 to #207
([run 48505268242](https://github.com/KaririCode-PHP/parser/actions/runs/48505268242))
left 283 of its 21,555 mutants undecided: 197 skipped, 24 timed out, 54
errors and 8 syntax errors. This record classifies each, kills the
survivors that tests can reach, and says why the rest stay as they are.

## 2. What the gate reported

| Run | Mutants | Killed | Escaped | Errors | Syntax errors | Timeouts | Skipped | MSI / strict | Runner-seconds |
|---|---|---|---|---|---|---|---|---|---|
| [48414727003](https://github.com/KaririCode-PHP/parser/actions/runs/48414727003), `3e02107` | 21,571 | 19,869 | 1,325 | 112 | 8 | 53 | 204 | 93.80 % / 93.55 % | 3,704.7 |
| [48448278137](https://github.com/KaririCode-PHP/parser/actions/runs/48448278137), #204 | 21,571 | 19,863 | 1,337 | 131 | 8 | 55 | 177 | 93.75 % / 93.49 % | 3,570.6 |
| [48505268242](https://github.com/KaririCode-PHP/parser/actions/runs/48505268242), `4676ef0` | 21,555 | 19,962 | 1,310 | 54 | 8 | 24 | 197 | 93.87 % / 93.75 % | 3,939.1 |

Every quality threshold passed; `4676ef0` failed the aggregate runtime
guard. Why, and the change that answers it, are in
[ADR-023](../ADR/ADR-023-compiled-code-cache-for-mutation-runs.md): the
same escaped mutants ran 1.5 to 2.1 times slower on four of its ten
runners than on #204's.

## 3. Method

The [earlier record](mutation-undecided-lexer-record.md#4-method)
describes the base: a worktree at CI's path, so that mutant IDs match CI's;
each mutant's exact command, from an Infection run with `--debug`; the
command rerun with a long deadline and stderr captured.

1. IDs. Skipped and timed-out mutants carry theirs in CI's text logs.
   Errors and syntax errors were matched by file, line, mutator and diff
   to a dry run (`--dry-run --debug`) over the 27 files concerned.
2. Commands. `PhpParser.php`: a local run of shard 0 with `--debug`. The
   other files: one Infection run per ID (`--id`, `--skip-initial-tests`,
   the dry run's coverage).
3. Reruns with a 20-second (`PhpParser.php`) or 30-second deadline.
4. Survivors (every covering test passes): a differential probe parses a
   corpus with the original and with the mutant and compares the canonical
   tree (spans included), the diagnostics and the passes run, under six
   configurations, each by a fresh parser and by one reused across the
   corpus: no semantic passes; binder and type checker; budgeted; PHP 8.4;
   PHP 8.5; with the AST cache. Corpus: the fixtures, 11,051 code literals
   of the test suite and 253 vendor files (11,314 sources) for
   `PhpParser.php`; a 960-source sample for the other files.
5. A survivor the probe tells apart gets a test. A survivor it does not,
   after reading the code, is equivalent, with the reason below.

## 4. Results

| File | CI: skipped / timeouts / errors / syntax | loops | recursion | killed late | new test kills | equivalent | does not compile |
|---|---|---|---|---|---|---|---|
| `Parser/PhpParser.php` | 63 / 4 / 0 / 0 | 17 | | 13 | 5 | 32 | |
| `Lexer/PhpLexer.php` | 20 / 9 / 19 / 0 | 38 | | 2 | | 7 | 1 |
| `Parser/Pratt/ExpressionParser.php` | 44 / 0 / 0 / 0 | 18 | | 21 | | 5 | |
| `Token/TokenCursor.php` | 35 / 0 / 0 / 0 | 5 | | | | 30 | |
| `Lexer/NativeTokenStream.php` | 17 / 2 / 0 / 0 | 2 | | 5 | | 12 | |
| `Token/SourceLines.php` | 1 / 1 / 8 / 0 | 1 | 7 | 1 | | 1 | |
| `Parser/Pratt/LiteralRules.php` | 5 / 1 / 0 / 0 | 6 | | | | | |
| `ValueObject/Span.php` | 6 / 0 / 0 / 0 | | | | | 6 | |
| `Parser/ResourceBudget.php` | 4 / 0 / 0 / 0 | | | | 2 | 2 | |
| `Parser/ResponseHeaderReads.php` | 0 / 0 / 5 / 0 | | 3 | | | | 2 |
| `Semantic/CallGraphComponents.php` | 0 / 2 / 1 / 0 | 3 | | | | | |
| `Semantic/Inheritance/TypeShape.php` | 0 / 0 / 3 / 0 | | 3 | | | | |
| `Parser/WriteContext.php` | 1 / 0 / 0 / 1 | | | | 1 | | 1 |
| `Diagnostic/DiagnosticBag.php` | 1 / 0 / 0 / 0 | | | | 1 | | |
| 15 other files | 0 / 5 / 18 / 7 | 6 | 1 | 1 | | | 22 |
| **Total** | **197 / 24 / 54 / 8** | **96** | **14** | **43** | **9** | **95** | **26** |

- **Loops** (96) and **recursion** (14): the mutant never ends. Its
  rerun was still running at the deadline, ran out of memory, or crashed
  PHP with a segmentation fault from unbounded recursion (a binary search
  of `SourceLines` with broken bounds, `TypeShape::parse()` calling itself
  on the same string). Infection reports such a mutant as timed out,
  errored or, once its covering classes add up to five seconds, skipped.
- **Killed late** (43): a test kills it, after Infection's five seconds.
  21 of `ExpressionParser.php`'s are killed only by `ChainLimitTest` and
  `ChainWithinLimitTest`, whose cases parse 8,192 chained operators, the
  limit they test (ADR-012 amendment): no smaller input reaches it, and the
  two classes run last among hundreds that cover the line.
- **Does not compile** (26): Infection 0.35.10 prints the mutated code
  without parentheses the operators need, and PHP rejects it: a nested
  ternary (`a ? b : c ? d : e`, 18) or a chained comparison
  (`$a <=> $b !== 0`, 8). PHP stops at compile time, so no test runs.
- **New test kills** (9) and the 13 of `PhpParser.php` killed late: the
  tests of section 5.
- **Equivalent** (95): no input can tell the mutant from the code.

### Equivalence, by reason

| Reason | Mutants | What it means |
|---|---|---|
| No observable effect | 22 | Internal span, history and projection paths of `TokenCursor`, `NativeTokenStream` and `Span`: every covering test passes and the probe finds the same trees, spans and diagnostics |
| Tie | 11 | `<` for `<=`, or `>` for `>=`, in a minimum or maximum: at equality both pick an equal value |
| Timing | 10 | The value only feeds a wall-clock timing (`lexMs`, the optimize time, `elapsedMs()`) or the instant a deadline compares at |
| Lookahead guard | 9 | The bound of an `isset()` on a lookahead index, whose fallback reads the same token |
| Redundant guard | 12 | `TokenCursor` ticks the cascade window when it is empty, which `tickCascade()` already ignores; a cascade reset no later diagnostic can feel; a read the next consume repeats |
| Fast path | 8 | An early return or shortcut whose fall-through computes the same result |
| Path choice | 6 | Which cursor parses, indexed or streaming, or how far the indexed one may go: both build the same tree and diagnostics (ADR-014) |
| Retention | 3 | How much token history a cursor keeps: memory, not output |
| PHP 8.6-syntax flag | 2 | The flag is noted more often, or a stale one survives: Php85CompatibilityRules walks a tree in which it reports nothing |
| Cache | 3 | A memo or a lazy cache filled again with the same values |
| Recorded in #205 | 7 | `PhpLexer.php`'s seven equivalents, at the lines #206 moved ([earlier record](mutation-undecided-lexer-record.md#6-triage-of-the-19-survivors)) |
| Built-in class, int-float sum | 2 | `class_exists(\PhpToken::class, true)` for `false`; `+ $ms` for `+ (float) $ms` |

## 5. What changed

[#209](https://github.com/KaririCode-PHP/parser/pull/209) adds or extends
five test classes:

- `ParserTerminationSentinelTest` parses two compact sources without a
  budget, one per cursor, under a one-second watchdog where pcntl is
  loaded. Alone, it fails within 1.1 s on each of the 18 `PhpParser.php`
  mutants that never end.
- `MutationParserEdgeInputsTest` pins what only slow tests reached or none:
  target-version errors that stay primary after a syntax error, the
  ten-token cascade window, statements chosen by their second token on
  both cursors, statement spans at the end of a source, a comment before
  a close tag, an aborted parse that leaves no notes to the next. It kills
  27 `PhpParser.php` mutants, 11 of them escaped in the gate.
- `MutationParserSupportEdgesTest` kills one mutant each of
  `DiagnosticBag.php`, `WriteContext.php` and `ResourceBudget.php` (two).
- `LexerTerminationSentinelTest`'s helper lexes within the same watchdog,
  and `LexerTerminationPathsTest` gains one source. Alone, the paths test
  fails within a second on all 38 `PhpLexer.php` loops.

Shard 0 (`PhpParser.php`), locally, before and after:

| | Killed | Escaped | Errors | Timeouts | Skipped | Seconds |
|---|---|---|---|---|---|---|
| `4676ef0` | 994 | 23 | 0 | 4 | 59 | 537.6 |
| with #209 (first sentinel, 3a27e40) | 1,030 | 9 | 1 | 0 | 40 | 435.0 |

A watchdog stops a loop only in the test that holds it: Infection runs a
mutant's covering classes fastest first, then in 125 ms buckets in coverage
order, and stops at the timeout. In the run above, nine of the 18 parser
loops met another class first, which loops without a watchdog until the
timeout. The loops stay correctly reported as timeouts or skips; a test
cannot choose its place in Infection's order.

## 6. Reproducibility of the gate

Three findings bound what one run can certify.

1. **Outcomes near the limits depend on the runner.** #204 repeated
   `3e02107`'s tree: the same 21,571 mutants, 51 with another outcome, all
   between killed, escaped, skipped, timed out and errored on the timeout
   or the memory limit; no mutant moved between killed and escaped.
2. **The order of tests is not stable.** Infection orders a mutant's
   covering classes by the JUnit times of the run's initial tests, and the
   unit and integration suites run in random order. Between two runs of one
   tree, 16 to 24 % of the killed mutants of shard 4 were killed by another
   test class.
3. **The set of mutants is not stable either.** Infection 0.35.10's
   `LogicalOr` and `LogicalAndAllSubExprNegation` keep, in a property that
   lives for the whole run, the first variable an `instanceof` chain
   tests; later chains on another variable count as mutable, chains on the
   same one ask reflection. Infection lists the source files in the
   directory order of the file system (Symfony Finder, unsorted), so the
   variable seen first, and with it the mutants of these two mutators,
   depend on the runner: shard 4 had 3,551 mutants in three runs and 3,547
   in `4676ef0`'s, with eight `LogicalOr` mutants of
   `ResponseHeaderReads.php`, `LocalDeclarationRules.php` and
   `ReceiverMethodExecution.php` absent and four of `PrettyPrinter.php`
   present instead.

None changes a threshold's verdict: the undecided share is 1.3 %, and the
MSI is computed over the decided mutants of the run itself.

## 7. PR #206's counts

[#206](https://github.com/KaririCode-PHP/parser/pull/206) took
`PhpLexer.php` from 1,139 mutants to 1,127 and its escaped mutants from 39
to 37, though it removed one escaped mutant. The raw text logs of the two
local runs, matched mutant by mutant through the diff of the source
(`difflib`, line by line), reconcile it: 15 mutants removed (8 killed, 6
skipped, 1 escaped: `L436 ReturnRemoval`), 3 added (killed variants of the
rewritten `(set)` test), and 15 of the 1,124 others with another outcome,
all near the timeout or the memory limit. The second escaped mutant,
`L1509 LessThan`, came out skipped in the second run. CI's shard 1 of
`4676ef0` has the 1,127.

## 8. The final tree

Two full gates ran on the tree with #209's tests and #210's compiled-code
cache ([ADR-023](../ADR/ADR-023-compiled-code-cache-for-mutation-runs.md)):

| Run | Undecided | `PhpParser.php` | `PhpLexer.php` | MSI / strict | Runner-seconds | Critical path |
|---|---|---|---|---|---|---|
| [48505268242](https://github.com/KaririCode-PHP/parser/actions/runs/48505268242), `4676ef0` | 283 | 67 | 48 | 93.87 % / 93.75 % | 3,939.1 (failed) | 584.1 |
| [48534971930](https://github.com/KaririCode-PHP/parser/actions/runs/48534971930), PR #210 | 229 | 39 | 40 | 93.90 % / 93.79 % | 3,061.8 | 481.0 |
| [48537340104](https://github.com/KaririCode-PHP/parser/actions/runs/48537340104), `56a5f39` | 258 | 39 | 51 | 93.96 % / 93.88 % | 3,489.7 | 547.8 |

`PhpParser.php`'s undecided mutants fell from 67 to 39 in both runs.
The rest moves with the runners: on `56a5f39`, the runners of shards 1,
3, 5 and 9 were 1.3 to 1.9 times slower than #210's, and the lexer's
shard ran on the slowest of them. Both runs passed the runtime guard; the
second kept 3 % of the 3,600 runner-seconds. At the fastest speed seen for
each shard in the two runs, the campaign now costs about 2,920
runner-seconds, against about 3,150 before the cache.

## 9. Open items

- Loops that another covering class meets first end only at Infection's
  timeout. A watchdog for every test class would end them sooner, but by
  wall-clock limit rather than by assertion; that is a separate decision.
- The remaining undecided mutants spend about five seconds each in every
  run; with the runners' spread they keep the runtime guard's margin small
  on a slow draw (3 % on `56a5f39`). Removing the timing-only and
  path-choice equivalents from the code, as #206 did for the lexer, would
  lower it without changing a limit.
- The 26 mutants that do not compile, and the run-dependent mutant set,
  come from Infection 0.35.10 and are reported upstream once confirmed on
  its current release.

## 10. Reproduction

```sh
# Worktree at CI's path, toolchain installed, as in the earlier record.
php .kcode/vendor/bin/infection --only-covering-test-cases --no-progress \
  --show-mutations=0 --threads=2 --debug --log-verbosity=all src/Parser/PhpParser.php
# Dry run over the other files, for IDs and coverage:
php .kcode/vendor/bin/infection --only-covering-test-cases --dry-run --debug \
  --log-verbosity=all --filter=<files>
# One mutant, logged with its command:
php .kcode/vendor/bin/infection --only-covering-test-cases --threads=1 --debug \
  --log-verbosity=all --skip-initial-tests --coverage=<dry run tmp> --filter=<file> --id=<ID>
```
