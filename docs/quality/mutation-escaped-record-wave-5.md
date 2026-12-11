# Escaped mutants, wave 5

**Status:** wave 5 of the classification of the gate's escaped mutants. The certification stays open: 577 escaped mutants of the gate are outside waves 1 to 5. The conformance defect this wave met and did not fix (section 6) was fixed by the change that followed it.  
**Date:** 2026-12-11.  
**Base:** `8b5f4ef` (merge of #227). The gate evidence is the full run of `main` `22c3ea4` ([run 48563087304](https://github.com/KaririCode-PHP/parser/actions/runs/48563087304)); the six files are unchanged since.  
**Toolchain:** PHP 8.4.28 with PCOV, PHPUnit 11.5.56, Infection 0.35.10, pinned by `devkit.lock`.  
**Evidence table:** [`mutation-escaped-wave-5.csv`](mutation-escaped-wave-5.csv), one row per mutant: file, line (in the gate's source), mutator, mutated code, outcome and its evidence.

## 1. Scope

After wave 4, the six files with the most escaped mutants: 102. Three more escaped mutants of the gate sit on lines the wave changed in two other files, and the table classifies them too.

| File | Escaped in the gate | Killed by a new test | Code removed | Defect fixed | Equivalent |
|---|---:|---:|---:|---:|---:|
| `src/Semantic/MethodDispatchResolver.php` | 18 | 13 | 5 | 0 | 0 |
| `src/Semantic/ReceiverFlowIndex.php` | 18 | 18 | 0 | 0 | 0 |
| `src/Semantic/ControlFlowRules.php` | 17 | 15 | 1 | 0 | 1 |
| `src/Semantic/NoDiscardFlowRules.php` | 17 | 15 | 0 | 0 | 2 |
| `src/Semantic/Inheritance/Inheritance.php` | 16 | 7 | 6 | 0 | 3 |
| `src/Semantic/DeclaredPropertyResolver.php` | 16 | 15 | 0 | 0 | 1 |
| **Total** | **102** | **83** | **12** | **0** | **7** |
| `src/Semantic/MethodLookup.php`, line 65 | 2 of 10 | 2 | 0 | 0 | 0 |
| `src/Semantic/ReceiverConstructorEffects.php`, line 73 | 1 of 4 | 0 | 1 | 0 | 0 |

The outcomes are those of waves 1 to 4. **Killed**: a test fails on the mutant; the table names it. **Removed**: the mutated code did nothing any input can observe and is gone, with the reason. **Fixed**: the mutant exposed a defect, now corrected. **Equivalent**: no input can tell the mutant from the source, for the reason the table gives; an equal output on many inputs was evidence, never the reason.

One `Inheritance.php` mutant (215) was killed on the base already, by a fixture row added after the gate run ("override on one property of two", e7ebe5f); the table names it.

## 2. Method

1. **The gate's settings, locally.** A worktree at the CI path, Infection per file with the gate's configuration on one PCOV coverage of the unit and integration suites. On the base it gave the gate's escaped set exactly for four files. `NoDiscardFlowRules.php` lacked one: Infection 0.35.10 does not generate the `LogicalAndAllSubExprNegation` of line 153 on this host, so its hunk was run against the suites. `Inheritance.php` lacked line 215, killed already (section 1).
2. **Each mutant against the current source**, by its diff hunk (by its line where the hunk's context changed), then the new tests run against it, recording the tests that fail. Three mutants of a flag this wave removed were run on `main`'s code instead, with the new test (`MethodDispatchResolver.php` 131, `MethodLookup.php` 65 twice).
3. **Oracles.** Every expectation that says what PHP does comes from Zend: `php -n -l` of 8.4.28 locally, the fixtures CI checks against Zend 8.5 and 8.6 (`inheritance-cases.php`), the verdicts of `SemanticConformanceClosureTest::testInstalledZendMatchesExpectedVerdicts`, and php-src's own tests (`nullable_void.phpt`, `void_with_class.phpt`, `never_with_class.phpt` of 8.4.28, 8.5.0 and 8.6.0) and source (`zend_inheritance_check_override()` of 8.5.0 checks the methods, then the properties). For dispatch, PHP's own run: inside `A`, `static::make()` called as `B` calls `B`'s public method and `self::make()` `A`'s private one. The other expectations are documented contracts: the limits of `ReceiverFlowIndex` (16 classes, 16 arguments), `MethodDispatchResolver` (16 targets), `DeclaredPropertyResolver` (256 classes, a lineage of 64, 256 members), the call graph's budget (1,024 sites), and the goto scan's checkpoints.
4. **Differential probes.** For `Inheritance.php`, the mutant and the source on candidate classes, at 8.4, 8.5 and 8.6, every error compared: a difference became a fixture row, checked first against `php -n -l`. For the return-type test of `ControlFlowRules.php`, the names a union, an intersection and a recovered type get.
5. **Infection again** on the six files and on every other file the wave changed, and every survivor matched by mutator and diff against this record.

## 3. Changes to the source

### Defect fixed

| Where | Defect | Now |
|---|---|---|
| `TypeDeclarationRules.php` | `void` and `never` outside a standalone type were reported as "Type void can only be used as a standalone type" and "Type never …". Zend says "Void can only be used as a standalone type" and "never can only be used as a standalone type", in 8.4, 8.5 and 8.6 (`nullable_void.phpt`, `void_with_class.phpt`, `never_with_class.phpt`); only `mixed` takes "Type mixed …". | Zend's message for each, from one table. Found while pinning that `?void` with `return 1;` reports the type alone (`ControlFlowRules.php` 93). |

### Code removed (12 mutants, and one outside the six files)

| File | Code | Why |
|---|---|---|
| `MethodDispatchResolver.php` | `$concrete === null` | A lineage starts at the class it is asked for, keyed by the name `exactObject()` and `NominalNameContext::normalize()` both give; `$lineage[$class]` is that class. |
| `MethodDispatchResolver.php`, `MethodLookup.php`, `ReceiverConstructorEffects.php` | the `instance` flag of `MethodLookup::select()` | It mattered only with a scope. `select()` takes the private scope alone: an instance call from a class scope passes it, a static call and a call from no scope do not. Three mutants of the flag were killable on `main`, where a static call took the lexical private method (`MethodDispatchResolver.php` 131, `MethodLookup.php` 65 twice); the new test kills them there. |
| `MethodDispatchResolver.php` | the `static` arm of `forwardedClass()` | `staticClass()` selects `static` as `validCalledClass()`, so the arm returned the class it was given. |
| `MethodDispatchResolver.php` | the declaration test of `validCalledClass()` | `isSubtype()` holds only for a declared class; under a class scope that is a class, and a called class that is none (an enum under its own scope) is refused by `classLineage()` before any lookup, as the test refused it. |
| `ControlFlowRules.php` | the union and intersection tests of `declaredReturnKind()` | Such a type is named after all its types (`void|int`, `A&B`, recovered `void|?`), never `void` or `never` alone. |
| `Inheritance.php` | `public` on `checkOverrides()` | Only `inherit()` calls it; it is private, and the class is final. |
| `Inheritance.php` | the scope test of `hooked()` | It reads the keys of the class's own table, whose properties are of its scope, as is the property `PropertyDeclarations::inherit()` makes of an override. |
| `Inheritance.php` | `$childSet === 0` in `setAccessError()` | A set rank is 0, 2 or 4 (`writeRank()`) and a visibility rank at least 1: a child without a set visibility passes the last test too. |
| `Inheritance.php` | the `private(set)` arm of the message | No child set rank exceeds 4, and a `private(set)` parent is final, which `propertyError()` reports first. |
| `Inheritance.php` | the kind test of `verifyOwnAbstract()` | Its only caller, `CompileTimeLinker::compiled()`, calls it for no abstract class, interface or trait, and a class's flags are readonly. |

## 4. Tests added

| Class or fixture | Covers |
|---|---|
| `MethodDispatchResolutionTest` | Receiver sets of 16 and 17 classes; abstract receivers and receivers that may be an int; `finalInstance()` in any case and on a static method; `SELF::MAKE()`, `Parent::make()`, `Static::make()`; a static call that takes the called class's method over a lexical private one, as PHP does; `(A)::make()`, `$x::make()` and `self`, `parent`, `static` without a class scope; a scope outside the receiver's lineage. |
| `AutomaticReceiverInferenceTest` | A returned or assigned call as a receiver site; literal and local arguments (16 kept, 17 dropped); arguments that may run code (a call, a heredoc); 16 receiver classes; which calls have a cell: not a nullsafe, dynamic, chained one, nor on `object`, `?A` or a reference alias. |
| `NoDiscardInterproceduralFlowTest` | Every discarded call of a body, with its targets and message; first-class callables; a discarded closure, arrow function or `new`; no duplicate of a legacy warning; a unit past the call graph's 1,024 sites. |
| `MutationDeclaredPropertyEdgesTest` | A global block: classes declared once, functions, 256 classes; only a plain access on an exact class; a parent named fully qualified; lineages of 64 classes and a cycle; 256 members; traits, `__GET` and promoted parameters, from a block and from an index. |
| `SemanticConformanceClosureTest` | Eight goto sources at 8.4, 8.5 and 8.6, each also in the Zend verdict list: a goto into an `if`, between loops around a `finally`, into a nested `finally`, between `finally` blocks around a loop, a label redefined in a loop, and out of a method, a closure and a property hook; `?void` and `?never` with `return 1;`, one error each; the goto scan's checkpoints, pinned at 16. |
| `inheritance-cases.php` | 6 sources with Zend's verdict at 8.4, 8.5 and 8.6: an `#[\Override]` method below an enum; `#[\Override]` on a method and a property that match nothing; one method of two overriding; an override inherited from a parent that overrode; `protected(set)` over a protected property; a final set hook redeclared, the get hook inherited. CI checks 8.5 and 8.6. |

## 5. Equivalent mutants (7)

- **A set read as a set** (4): `$required` and `$sites` are read only through `isset()` (`NoDiscardFlowRules.php` 59, 98); so are the overriding properties and methods (`Inheritance.php` 285, 572).
- **A label has no children** (1): falling through from a label visits nothing; it is neither a loop nor a `finally` (`ControlFlowRules.php` 237).
- **A test that only narrows a type** (1): with an index the owner is a key `classLineage()` gave, so `$nominal` is set; it is null only without an index, which the first test covers (`DeclaredPropertyResolver.php` 126).
- **A flag that only skips work** (1): `needsAbstractCheck()` runs only for a class not declared abstract that `compiled()` let through, so the class's own flag is false there; set by the mutant, it only makes `checkAbstract()` scan classes that inherit nothing abstract, and the scan finds nothing (`Inheritance.php` 85).

## 6. Found and left

- **`#[\Override]` on a property hook.** Zend checks it as it checks a method: `class C { public int $p { #[\Override] get => 2; } }` and the same below a parent without `$p` are rejected ("C::$p::get() has #[\Override] attribute, but no matching parent method exists"; `php -n -l` of 8.4.28; in 8.5.0 inside the property loop of `zend_inheritance_check_override()`). The parser reported nothing. Open in the ledger since #215 (P0-PHP85); the probes of `Inheritance.php` met it again. *Fixed by the change after this record:* the hook's `#[\Override]` is checked as Zend checks it, pinned by Zend's verdicts on 22 sources ([ADR-018](../ADR/ADR-018-compile-time-class-linking.md#amendment--override-on-property-hooks-2026-12-11)).

## 7. Results

Infection, per file, before and after, on the CI path with the gate's settings (local host, two threads):

| File | Mutants | Escaped | MSI |
|---|---|---|---|
| `MethodDispatchResolver.php` | 109 → 99 | 18 → 0 | 83.49 % → 100 % |
| `ReceiverFlowIndex.php` | 67 → 71 | 18 → 0 | 73.13 % → 100 % |
| `ControlFlowRules.php` | 186 → 182 | 17 → 1 | 90.86 % → 99.45 % |
| `NoDiscardFlowRules.php` | 83 → 86 | 16 → 3 | 80.72 % → 96.51 % |
| `Inheritance.php` | 415 → 396 | 15 → 3 | 96.39 % → 99.24 % |
| `DeclaredPropertyResolver.php` | 139 → 145 | 16 → 1 | 88.49 % → 99.31 % |

The counts before are the local ones (section 2). Infection mutates only the lines the suites cover here, so new tests add the mutants of lines no test reached before. After, every survivor is a mutant this record classifies as equivalent, except one the new coverage generated, on a line no test reached before:

- **`NoDiscardFlowRules.php` 154, `FalseValue`**, the return of `ordinaryCall()` for a site that is no call: equivalent. `CallGraphTargetResolver::targets()` names targets only for function, static and method calls, so such a site (a `new`, a closure, an arrow function) is unresolved, and `report()` stops at `isUnresolved()` either way.

The other files the wave changed: `MethodLookup.php` 10 → 8 escaped, `ReceiverConstructorEffects.php` 4 → 3 (the gate's counts before; neither file changed since), and `TypeDeclarationRules.php` 3, the equivalents of wave 2 (gate lines 250, 327, 450). None of their survivors is on a line this wave changed; the eleven of the first two stay open for a later wave.

## 8. Validation

Locally, on the CI path:

| Check | Result |
|---|---|
| Unit, integration and conformance suites | 4,079 tests, 176,252 assertions, all pass; 48 skipped, the Zend 8.6 differential of each PHP 8.6 lint case, which this host cannot run |
| PHPStan, Psalm | No errors |
| Documentation checks, secret scan | Pass; no finding |
| Code style (`kcode cs:fix --check`) | None to fix |
| Complexity budgets (`composer complexity`) | 2,622 methods within budget and the 38 accepted breaches of `main` |
| Selective mutation, as the pull request's lane runs it | 54 mutants on the changed lines of the six changed files, all killed; the guard passes |
| Output of `main` against the change | The parser corpus (11,314 sources), the php-src 8.4.28 tests (21,216) and the packages (20,734), parsed alone, with the semantic passes at 8.4, 8.5 and 8.6, and printed, comparing the tree, every diagnostic and the printed source. Nothing differs parsed alone or printed, and no package differs. With the semantic passes eight sources differ at each version, all by the message of `void` or `never` outside a standalone type: three php-src tests (`nullable_void`, `union_types/void_with_class`, `union_types/never_with_class`), whose expected output the parser now gives, and five corpus sources from `SemanticConformanceClosureTest`. |
| Instruction gate (ADR-021) | Run by the pre-push hook; recorded in the ledger |

## 9. Reproduction

As for [wave 1](mutation-escaped-record-wave-1.md#9-reproduction), with `--filter` naming each file of this wave. The gate evidence is the `shard-*` artifacts of run 48563087304.
