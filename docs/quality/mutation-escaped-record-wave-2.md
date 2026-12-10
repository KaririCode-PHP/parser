# Escaped mutants, wave 2

**Status:** wave 2 of the classification of the gate's escaped mutants. The certification stays open: 948 escaped mutants of the gate are outside waves 1 and 2.  
**Date:** 2026-12-10.  
**Base:** `8ba34bdc191d7f46fd4761067913d8b9f5617df9` (merge of #217). The gate evidence is the full run of `main` `22c3ea4` ([run 48563087304](https://github.com/KaririCode-PHP/parser/actions/runs/48563087304)); four of the five files are unchanged since, and `TypeDeclarationRules.php` lost one escaped mutant to wave 1 ([record](mutation-escaped-record-wave-1.md)).  
**Toolchain:** PHP 8.4.28 with PCOV, PHPUnit 11.5.56, Infection 0.35.10, pinned by `devkit.lock`.  
**Evidence table:** [`mutation-escaped-wave-2.csv`](mutation-escaped-wave-2.csv), one row per mutant: file, line (in the gate's source), mutator, mutated code, outcome and its evidence.

## 1. Scope

After wave 1, the five files with the most escaped mutants: 149.

| File | Escaped in the gate | Killed by a new test | Code removed | Defect fixed | Equivalent |
|---|---:|---:|---:|---:|---:|
| `src/Semantic/Inheritance/UserClasses.php` | 31 | 12 | 0 | 0 | 19 |
| `src/Semantic/ControlFlowBuilder.php` | 30 | 25 | 0 | 0 | 5 |
| `src/Semantic/OverrideConstantRules.php` | 30 | 25 | 0 | 0 | 5 |
| `src/Semantic/TypeDeclarationRules.php` | 29 | 24 | 2 | 0 | 3 |
| `src/Semantic/PhpHeapTransfer.php` | 29 | 19 | 0 | 0 | 10 |
| **Total** | **149** | **105** | **2** | **0** | **42** |

The outcomes are those of wave 1. **Killed**: a test fails on the mutant; the table names it. **Removed**: the mutated code did nothing any input can observe and is gone, with the reason. **Equivalent**: no input can tell the mutant from the source, for the reason the table gives; an equal output on many inputs was evidence, never the reason.

## 2. Method

1. **The gate's settings, locally.** A worktree at the CI path, Infection per file with the gate's configuration on one PCOV coverage of the unit and integration suites. On the base it gave the gate's escaped set exactly, mutator by mutator and diff by diff, for all five files.
2. **Each mutant against the current source**, by its diff hunk (by its line where the hunk no longer applies), then the new test classes run against it.
3. **Oracles.** Every expectation that says what PHP does comes from Zend: `php -l` of 8.4.28 locally, and for 8.5 and 8.6 the fixtures CI checks against each binary (`inheritance-cases.php` for the linker, columns 8.4, 8.5 and 8.6; `php86-lint-cases.php` and `php86-composition-cases.php` for Override on constants). The other expectations are the documented contracts of the code: the budget's checkpoints (`BudgetAccountingContractTest` pins exact counts, as the tests here do for the passes alone), the work and vertex limits of `ControlFlowBuilder`, and the states of the heap analysis.
4. **Differential probes.** The source and a mutant compared on the same inputs: for `UserClasses`, the php-src 8.4.28 `Zend/tests` and the 480 inheritance fixtures (5,553 sources) with the semantic passes at 8.4 and 8.6; for `PhpHeapTransfer`, the 268 heap-test snippets in three policies and targeted snippets, comparing the state of every vertex, not only the exit.
5. **Infection again** on the five files, and every survivor matched by mutator and diff against this record.

## 3. Changes to the source

### Code removed (2 mutants)

| File | Code | Why |
|---|---|---|
| `TypeDeclarationRules.php`, `PhpTypeChecker.php` | the function branch and the fallback of `classScope()`, and its `$inherited` parameter | The type checker calls it for class-likes only; functions and closures set their class scope where it enters them (`enterCallableTypeScope()`). It now takes a class-like. |
| `TypeDeclarationRules.php` | the PHP 8.4 return of `relativeName()` | On 8.4 the type checker knows no class for `self` and `parent` (`knownRelativeNames()` gives none), so the names stay as written without it. |

No defect was found: every killed mutant changed a behaviour the source already had right.

## 4. Tests added

| Class or fixture | Covers |
|---|---|
| `MutationOverrideConstantEdgesTest` | Where `#[\Override]` on constants reads declarations and imports (braced namespaces, names after an empty one, a later `use`, conditional and anonymous classes), which parents are known, when the search ends (every member, every composed constant, every parent, an unknown trait or interface, an interface using a trait), each in both execution paths; the pass's polls of the budget, counted exactly. |
| `MutationTypeDeclarationEdgesTest` | Closure and arrow-function return types, `void` in capitals in a union, qualified classes in an intersection, a namespace-relative name in the global namespace (each as `php -l` of 8.4.28 reports it); the polls while checking unions, intersections and DNF types, the rarest-posting search included. |
| `MutationControlFlowEdgesTest` | The work and vertex limits at their exact values, through branches, switch cases, finally copies and for-loop expressions; a sequence rejected before its statements are read; the polls of a switch and of a finally copy that runs out of work; which vertices of a try region may throw (catch and finally bodies, handler entries, jumps, empty conditions, inline HTML); the region after a try; the loop targets a finally keeps; a finally that is no `FinallyNode`. |
| `MutationHeapTransferEdgesTest` | Proofs that name no class (`\`); accesses the analysis does not follow (an unknown receiver or object, several allocations, a static property, a nullsafe chain, a nested write to an unknown array, a reference into an unknown array, a magic constant returned, a property write into an array region); `unset()` of several variables; a write at candidate keys of an aliased array; the objects a summarized array return exposes; an untracked read beside element references. |
| `php86-lint-cases.php`, `php86-composition-cases.php` | Seven lint and three runtime cases of Override on constants, checked by CI against Zend 8.6. |
| `inheritance-cases.php` | Eleven sources with Zend's first error at 8.4, 8.5 and 8.6: methods differing in case, `#[\Override]` on methods, properties and promoted properties in each order, an interface extending one with `__toString()`, a constructor named in another case, a promoted property after a plain parameter, a set hook wider than its property, a hook made final. The 8.4 column is that of `php -l` of 8.4.28; CI checks 8.5 and 8.6. |

## 5. Equivalent mutants (42)

Grouped by reason; each row of the table gives its own.

- **`isset()` on a value set to `false`** (5): `TypeDeclarationRules.php` 250, 327 and 450, `OverrideConstantRules.php` 262, `UserClasses.php` 66. Nothing reads the value.
- **Fast paths** (4): the Override lookup cache gives the sets its loops compute, and exists only without a budget (`OverrideConstantRules.php` 193, 305); an invalidated heap state stays invalidated through every transition, and no condition makes it unreachable, since type transfer passes a state with unknown aliases unchanged (`PhpHeapTransfer.php` 50); `writeArrayElement()` is the general path for one key (576).
- **Loops that run only with a budget** (2, `OverrideConstantRules.php` 197 and 310): `?->` on the budget there never meets null.
- **After the build is unsupported** (3, `ControlFlowBuilder.php` 76, 118, 247): every later step returns at its first check, whatever the depth counter or the loop does.
- **Guards whose condition cannot fail** (5): a non-literal jump level has no loop target either way (`ControlFlowBuilder.php` 298); the level is at least 1, as `(int)` saturates at `PHP_INT_MAX` (332); a reachable environment holds no bottom type and only an array-typed variable has a snapshot (`PhpHeapTransfer.php` 560); a slot the array never registered has one definite write target (427); `writeReferencePath()` invalidates a missing array as `writePath()` on none does (581).
- **Checks repeated downstream** (5, `PhpHeapTransfer.php`): registering a reference to a property whose cell is unknown invalidates the state (214); `canAssignExplicitSources()` rejects a source that is the target itself (441 twice, 442); sources are appended in order, so the keys of the entries never show (372).
- **Linker data nobody reads** (18, `UserClasses.php`): the `simple` flag of a class with an error (62); the abstract flag, which `verifyOwnAbstract()` confirms (146); the interface names of an enum or of a class declaring `__toString()`, only tested for being empty (187, 214, 218); anonymous class names, which print up to their NUL byte and are never registered (189); a required count shifted alike on both sides of every comparison (225, 425); the return type of `__toString()`, whose class is never linked while compiling (239, 240); a default before the last required parameter, which `Declaration::of()` never prints (279); a set hook on an untyped property, whose class the type checker has already rejected (357).

## 6. Found and left

- **One message differs from Zend's.** `#[\Override]` on a parameter that is not promoted gets `Attribute "Override" cannot target parameter`; Zend adds `(allowed targets: method)`, as the linker's message for a promoted one does. Both reject the source, which is what the conformance corpus compares.
- **Mutants the gate never generated.** Infection mutates covered lines only. The new tests cover lines no test reached, and five mutants appear there: three in `ControlFlowBuilder.php`, one in `OverrideConstantRules.php`, one in `PhpHeapTransfer.php` (line 679, the region check of a property write, killed by `testAPropertyWriteIntoAnArrayRegionIsNotResolved`). All five are killed.

## 7. Results

Infection, per file, before and after, on the CI path with the gate's settings (local host, two threads):

| File | Mutants | Escaped | MSI |
|---|---|---|---|
| `UserClasses.php` | 355 → 355 | 31 → 19 | 91.27 % → 94.65 % |
| `ControlFlowBuilder.php` | 242 → 245 | 30 → 5 | 87.60 % → 97.92 % |
| `OverrideConstantRules.php` | 247 → 248 | 30 → 5 | 87.85 % → 97.98 % |
| `TypeDeclarationRules.php` | 258 → 250 | 29 → 3 | 88.76 % → 98.80 % |
| `PhpHeapTransfer.php` | 442 → 443 | 29 → 10 | 93.44 % → 97.74 % |

Every survivor is a mutant this record classifies as equivalent; no mutant of new or changed code survives. The errors and the timeout left (`UserClasses.php`, four errors; `OverrideConstantRules.php`, one timeout) are those of the base.

## 8. Validation

Locally, on the CI path:

| Check | Result |
|---|---|
| Unit and integration suites | 3,740 tests, 153,083 assertions, all pass; 30 skipped, the Zend 8.6 differential of each PHP 8.6 lint case, which this host cannot run (23 on `main`, plus the 7 new cases) |
| PHPStan, Psalm | No errors |
| Code style (`kcode cs:fix --check`) | None to fix |
| Complexity budgets (`composer complexity`) | 2,604 methods within budget and 38 accepted breaches, as on `main` |
| Output of `main` against the change | The parser corpus (11,314 sources), the php-src 8.4.28 tests (21,216) and the 100 packages (20,734), each with the semantic passes at 8.4, 8.5 and 8.6, comparing the tree and every diagnostic: no difference. Only the type checker's code changed, so wave 1's syntax-only and lexer modes were not run. |
| `UserClasses.php` equivalents | Each of the 19 against the source on 5,553 sources (php-src `Zend/tests` and the inheritance fixtures) at 8.4 and 8.6: no difference |
| Instruction gate (ADR-021) | Passed at `a70b6d6`: 0.6741 on nikic/php-parser's `lib`, 0.6734 on Symfony and 0.6774 on the package's own `src`, the ratios of wave 1 |

## 9. Reproduction

As for [wave 1](mutation-escaped-record-wave-1.md#9-reproduction), with `--filter` naming each file of this wave. The gate evidence is the `shard-*` artifacts of run 48563087304.
