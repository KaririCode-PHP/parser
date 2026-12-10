# Escaped mutants, wave 1

**Status:** wave 1 of the classification of the gate's escaped mutants. The certification stays open: 1,097 escaped mutants of the gate are outside this wave.  
**Date:** 2026-12-10.  
**Base:** `53fe02b4919189312bc6067961e615f53e24120d` (merge of #214). The gate evidence is the full run of `main` `22c3ea4` ([run 48563087304](https://github.com/KaririCode-PHP/parser/actions/runs/48563087304)), whose `src/` is the same.  
**Toolchain:** PHP 8.4.28 with PCOV, PHPUnit 11.5.56, Infection 0.35.10, pinned by `devkit.lock`.  
**Evidence table:** [`mutation-escaped-wave-1.csv`](mutation-escaped-wave-1.csv), one row per mutant: file, line (in the base's source, as the gate reports it), mutator, mutated code, outcome and its evidence.  
**Correction (wave 3):** two equivalents of `StringInterpolation.php`, the `CastString` mutants of lines 471 and 474, were wrong. A heredoc whose closing marker is indented by more than 65,535 characters makes the `{0,n}` pattern fail to compile; `preg_replace()` returned null, and the cast turned the part's text into an empty string. Both are now fixed ([wave 3](mutation-escaped-record-wave-3.md#8-corrections-to-earlier-waves)); the CSV marks them so. The counts below are those of this wave as merged.

## 1. Scope

The gate left 1,315 mutants escaped. This wave takes the five files with the most: 217 mutants. The pull request's selective lane, which mutates the changed lines of every changed file, found one more: an escaped mutant of the gate on a line of `TypeDeclarationRules.php` this wave changed. It is in the last row.

| File | Escaped in the gate | Killed by a new test | Code removed | Defect fixed | Equivalent |
|---|---:|---:|---:|---:|---:|
| `src/Semantic/PhpTypeChecker.php` | 57 | 13 | 3 | 1 | 40 |
| `src/Semantic/HeapFlowState.php` | 53 | 22 | 0 | 0 | 31 |
| `src/Lexer/PhpLexer.php` | 38 | 14 | 9 | 0 | 15 |
| `src/Parser/Pratt/StringInterpolation.php` | 37 | 8 | 7 | 0 | 22 |
| `src/Semantic/Inheritance/CompileTimeLinker.php` | 32 | 19 | 0 | 0 | 13 |
| `src/Semantic/TypeDeclarationRules.php`, one line | 1 of 30 | 0 | 1 | 0 | 0 |
| **Total** | **218** | **76** | **20** | **1** | **121** |

An outcome is one of four. **Killed**: a test fails on the mutant; the table names it. **Removed**: the mutated code did nothing any input can observe and is gone, with the reason. **Fixed**: the mutant exposed a defect, now corrected, and the test of the correction kills what replaced it. **Equivalent**: no input can tell the mutant from the source, for the reason the table gives; an equal output on many inputs was evidence, never the reason.

## 2. Method

1. **The gate's settings, locally.** A worktree at the CI path, Infection per file with the gate's configuration (two threads, 5 s timeout, the OPcache file cache of ADR-023) on one PCOV coverage of the unit and integration suites. Before any change it gave the gate's escaped set exactly for four files. In `PhpLexer.php` it gave 30 of the 38: the other 8 (lines 521, 1502, 1506 and 1507) were skipped locally because their covering tests took longer than the timeout on this host, so they were analysed by hand and by the probes below.
2. **Each mutant against the current source.** A mutant's diff hunk applied to the source as it stood, then the new test classes run against it, so a cut or a fix elsewhere never hid or faked a kill.
3. **Differential probes.** The source and the mutant compared on the same inputs, by a digest of everything observable: the parser corpus (11,314 sources) and hand-written edge inputs, parsed alone, with the semantic passes at 8.4, 8.5 and 8.6, lexed by `PhpLexer` with and without a budget, and parsed under a budget, counting every poll of the budget; the 268 snippets the heap-analysis tests pass to their `analyse()` helper, with three configurations of the transfer function; generated inputs that saturate each heap component; and random sequences of `HeapFlowState` operations, 13,000 for every mutant and 19,000 more for those no other input told apart. A difference became a test; no difference was only a pointer to look for the reason.
4. **Dead code.** Each removal was argued from the code, then checked: a copy of `src/` with a `LogicException` where the removed code assumed it never got, run over 53,264 sources (the parser corpus, the `--FILE--` sections of the php-src 8.4.28 tests, the 100 Packagist packages of the conformance corpus), parsed and lexed with and without a budget. None fired.
5. **Infection again** with the same settings on the five files and on the two others the change touches (`TypeDeclarationRules.php`, `TypeDeclarationScope.php`), and every survivor matched by mutator and diff against this record or, outside the wave, against the gate's escaped set.

## 3. Changes to the source

### Code removed (20 mutants)

All but one row did nothing any input can observe; the `ltrim()` row changes one output, as noted.

| File | Code | Why |
|---|---|---|
| `PhpTypeChecker.php`, `TypeDeclarationRules.php`, `TypeDeclarationScope.php` | `$inNamespace`, `FLAG_IN_NAMESPACE` and the mask that dropped it | The flag was set in the scope of each type check and never read: `TypeDeclarationRules` masked it out before every use. The scope now carries only the class scope (`$classScope`). |
| `TypeDeclarationRules.php` | `$inCompound`, which let `void` and `never` pass in a union | Only those two names depend on it, and a union rejects both before: unqualified in `unionMemberViolation()` ("can only be used as a standalone type"), qualified as "must be unqualified". The selective lane found this one. |
| `PhpTypeChecker.php` | `ltrim()` of a set hook's type names | A qualified built-in name (`\string`) is already an error, "Type declaration 'string' must be unqualified". Reading it as `string` added a second error, which Zend does not report: `public int $x { set(\string $v) {} }` now gets the one error Zend gives. |
| `StringInterpolation.php` | `$j + strlen($p[0]) <= $bodyEnd` after `$name->prop` | The closing delimiter (`"`, `` ` ``, a line break before the heredoc label) is no name byte, so a name never ends past the body. |
| `StringInterpolation.php` | `if ($close >= $bodyEnd) return null;` in `$name[offset]` and its parameter | The lookahead `(?=\])` finds the `]` inside the body: no closing delimiter is one. |
| `StringInterpolation.php` | `$t->lexeme[$from - 1] === "\n"` before stripping a heredoc's indentation | A literal part starts the body or follows an interpolation, and no interpolation ends with a line break. |
| `PhpLexer.php` | `stepsUntilCheckpoint = 2048` in `fragment()` | Dead store: the first checkpoint fires at the fragment's offset and resets the count first, as #206 found for `tokens()`. |
| `PhpLexer.php` | `offset + 2 <= length` before a short open tag | `strpos()` found `<?` at that offset. |
| `PhpLexer.php` | `$isDoc` in `scanBlockComment()` | Assigned, never read. |
| `PhpLexer.php` | the `$lastNl === false` branch after a heredoc | The opener ends with a line break, so the lexeme always has one (now an `assert()`). |
| `PhpLexer.php` | `if ($next !== "\n") return;` after `?>` and `\r` | The next condition is false for the same byte. |

### Defects found and fixed

- **A set hook typed on one side only.** `public int $x { set($v) {} }` and `public $x { set(int $v) {} }` are compile errors in Zend ("Type of parameter $v of hook B::$x::set must be compatible with property type"); the type checker accepted both, as its check gave up when either type was missing. It now rejects a parameter typed on one side only and accepts it untyped on both, as Zend does (`mixed` included). With the semantic passes, php-src's `set_value_parameter_type_variance_001` and `_005` now get the verdict `php -l` of Zend 8.4.28 gives; `_002`, `_003`, `_004`, `_006` and `_007` agree as before (`_003` and `_007` fail only at run time, so both accept them).
- **Where a heredoc body is polled.** `heredocEnd()` scans the body from the line after the opener but kept the opener's line and column, so a cancellation inside the body reported the wrong position (line 1, column 1025 for offset 1032 on line 2). It now reports where it is.

## 4. Tests added

| Class | Covers |
|---|---|
| `MutationLinkerEdgesTest` | A type-check error elsewhere does not stop linking; PHP 8.4's `#[\Override]` on a property stops the class; a method error wins over an unresolved property, which keeps the class for run time unless the parent's property is private; which errors count as inside a class; an error reading a class is its only one; the budget per statement, the classes released when it stops the link; class-likes given out of order. Full-parser expectations match `php -l` of 8.4.28. |
| `MutationTypeCheckerEdgesTest` | Set-hook parameter types (eleven cases, each checked against Zend 8.4.28); a hook body checked as a method body of its class; partial application checked for 8.6 only; what `self` and `parent` name from 8.5; a finally block checked once; names of an empty braced namespace; a cancelled walk checks no further node; under a budget every pass runs whatever the source holds. |
| `MutationInterpolationEdgesTest` | Braces nested in a braced interpolation, a heredoc's first-line indentation, a backtick unescaping its delimiter, a name starting with byte 0x80, errors reported to a bag and none without one. |
| `MutationHeapFlowEdgesTest` | A heap or the arrays saturating alone; an array with element references assigned by value or retyped; offsets of an array without a known value or with unknown keys; an array extracted from its own element; literal and copy sources that do not qualify; the backing every entry of a literal shares. |
| `MutationLexerScanEdgesTest` | Strings nested in interpolations; the `yield from` lookahead over an unterminated comment or one ending the source; positions after block comments and heredocs; a fragment releasing its source when closed early or cancelled; where the budget is polled: every 1,024 bytes, after a comment's `//`, at a heredoc body's first byte, and at the right column after a heredoc opener inside an interpolation. |

## 5. Equivalent mutants (121)

Grouped by reason; each row of the table gives its own.

- **Feature gates that only run more** (28, `PhpTypeChecker.php`): a mutated feature mask runs a pass for which the source has no candidate (`goto`, attributes, `#[\Override]`, partial application, `#[\NoDiscard]`), and the pass finds nothing; the outputs were identical on the parser corpus at 8.5 and 8.6. Under a budget such a mutant can add polls of the goto and attribute passes. The documented contract, "every original traversal and checkpoint must execute", bounds the polls from below, and `testUnderABudgetEveryPassRunsWhateverTheSourceHolds` kills the mutant that polls less.
- **Sentinels, bounds and casts** (20): values compared only by sign or range (`haltIn`, `finallyLoopDepth`, a progress sentinel and guard, a closing-label length), casts of values that already have that type, a `break` that a `continue` would replace with the same false loop condition, and searches or bodies that start one byte off on bytes that are no line break.
- **Fast paths** (20): an early return or a guard whose general path gives the same result: `CompileTimeLinker.php` lines 122, 233 and 328–376, `PhpLexer.php` 709, `StringInterpolation.php` 495, `HeapFlowState.php` 939, and the source checks of `canAssignExplicitSources()`, whose every rejection (the target itself, an unknown or array type, unknown points, a pending slot) makes `bindReference()` or `synchronizeReferenceArrays()` invalidate the state.
- **Invariants of the heap domain** (14, `HeapFlowState.php`): an owner with element references is independent, or `normalize()` would have invalidated the state; a pending owner's slots are pending too; `array_values()` of lists read by value; a missing snapshot gives no cell; a region allocated twice has its property cells forgotten and weakly written; key facts recorded only for one write target.
- **Invalidated heap states** (9, `HeapFlowState.php`): an invalidated state stays invalidated through any transition, which normalizes it again, and all invalidated states are equal.
- **Spans and parts nobody reads** (9, `StringInterpolation.php`): spans of the arrow and `[` tokens the expression parser does not use, empty literal parts that `append()` drops, a spread of a one-token list.
- **The lexer's step counter** (4): it fires a checkpoint after 2,048 polls without 1,024 bytes of progress, for scanners that revisit bytes. No scanner polls more than about 1.5 times per byte; over the parser corpus and the generated inputs (11,773 sources) the counter never fell below 513. Kept as a guard.
- **Other** (17): lexer polls repeated at the offset just polled, which only spend a step (`PhpLexer.php` 317, 521, 1125); a column that is 0 where a closing label starts a line (1019); the linker on a class-like that starts where a statement ends (171), on the scope after an empty braced namespace (192) and on a member typed on one side only (397); undispatched nodes in the type checker's walk (276–278), absent parent names read through `?? $name` (372, 388, 394), and branches that do nothing for the node at hand (390, 455, 514, 657).

## 6. Found and left

- **Which error is reported first.** On PHP 8.4, Zend reports `#[\Override]` on a property where it compiles that property, before the errors of later members; the parser reports the type checker's error of the later member (for example `class B { #[\Override] public int $p; public function __toString(int $bad) {} }`). Both reject the source, which is what the conformance corpus compares. `testAnErrorReadingAClassIsTheOnlyOneReportedForIt` pins the linker's part: after an error reading a class it reports nothing more about it.
- **`#[\Override]` on property hooks** is not checked: Zend rejects `class B { public int $p { #[\Override] get => 1; } }` ("B::$p::get() has #[\Override] attribute, but no matching parent method exists"), and the parser accepts it. This is one of the compile-time checks still open under P0-PHP85.

## 7. Results

Infection, per file, before and after, on the CI path with the gate's settings (local host, two threads):

| File | Mutants | Escaped | MSI |
|---|---|---|---|
| `CompileTimeLinker.php` | 187 → 187 | 32 → 13 | 82.89 % → 93.05 % |
| `PhpTypeChecker.php` | 327 → 327 | 57 → 40 | 82.57 % → 87.77 % |
| `StringInterpolation.php` | 554 → 538 | 37 → 22 | 93.32 % → 95.91 % |
| `HeapFlowState.php` | 506 → 506 | 53 → 31 | 89.53 % → 93.87 % |
| `PhpLexer.php` | 1,127 → 1,113 | 30 → 10 (8 more skipped locally) | 97.24 % → 99.07 % |
| `TypeDeclarationRules.php` (before: the gate's figures) | 267 → 258 | 30 → 29 | 88.76 % → 88.76 % |

Every survivor in the five files is a mutant this record classifies as equivalent. The 29 in `TypeDeclarationRules.php` are the gate's escaped mutants outside this wave, none on a changed line; `TypeDeclarationScope.php` has no mutant. No mutant of new or changed code survives. The errors and the timeout left (`PhpTypeChecker.php` line 310, `PhpLexer.php` lines 477 and 697) are those the gate already reported and #209 classified.

## 8. Validation

Locally, on the CI path, before each push:

| Check | Result |
|---|---|
| Unit and integration suites | 3,662 tests, 152,756 assertions, all pass; 23 skipped, as on `main` |
| PHPStan, Psalm | No errors |
| Code style (`kcode cs:fix --check`) | 586 files, none to fix |
| Complexity budgets (`composer complexity`) | 2,604 methods within budget and 38 accepted breaches, as on `main` |
| Dead code (section 2, step 4) | 53,264 sources parsed and lexed, with and without a budget: no removed path reached |
| Output of `main` against `7ffe9a4` | The parser corpus (11,314 sources), the php-src 8.4.28 tests (21,216) and the 100 packages (20,734), each source in seven modes: parsed alone; with the semantic passes at 8.4, 8.5 and 8.6; lexed with and without a budget; parsed with the semantic passes under a budget, counting every poll. Only `set_value_parameter_type_variance_001` and `_005` differ, in the four modes with the semantic passes: both are now rejected, as by Zend. |
| Output of `7ffe9a4` against the removal of `$inCompound` (`229dd2b`) | No difference: the three corpora with the semantic passes at 8.4, and 360 edge inputs at 8.4, 8.5 and 8.6, ten type names (`void` and `never` in two cases each, `callable`, `mixed`, `int`, `iterable`, `self`, `static`), each plain, qualified and namespace-relative, in twelve places (unions, DNF types, nullable and alone; properties, constants, parameters, promoted parameters, set hooks, return types) |
| Instruction gate (ADR-021) | Passed at `0ee212f` and at `229dd2b`, both times 0.6741 on nikic/php-parser's `lib`, 0.6734 on Symfony and 0.6774 on the package's own `src` (`main`: 0.674, 0.673 and 0.678) |

In CI, the pull request's selective lane on `7ffe9a4` ([run 48615589316](https://github.com/KaririCode-PHP/parser/actions/runs/48615589316)) mutated the changed lines: 41 mutants, 40 killed, 1 escaped, the `$inCompound` mutant of section 3, since removed.

## 9. Reproduction

```bash
git worktree add /home/runner/work/parser/parser <revision>   # the CI path: Infection's mutant IDs depend on it
cd /home/runner/work/parser/parser                             # with vendor/ and .kcode/ installed
eval "$(tools/quality/mutation-opcache.sh --export)"
php -d extension=pcov.so -d pcov.enabled=1 -d pcov.directory=src .kcode/vendor/bin/phpunit \
  --testsuite=unit,integration --coverage-xml=build/cov/coverage-xml --log-junit=build/cov/junit.xml
.kcode/vendor/bin/infection --configuration=infection.json5 --skip-initial-tests --coverage=build/cov \
  --filter=src/Semantic/PhpTypeChecker.php --threads=2 --only-covering-test-cases \
  --min-msi=0 --min-covered-msi=0
```

The gate evidence is the `shard-*` artifacts of run 48563087304.
