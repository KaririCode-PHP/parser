# Escaped mutants, wave 4

**Status:** wave 4 of the classification of the gate's escaped mutants. The certification stays open: 682 escaped mutants of the gate are outside waves 1 to 4. The conformance defect this wave found (section 6) was fixed by the change that followed it.  
**Date:** 2026-12-10.  
**Base:** `0e84618b` (merge of #223). The gate evidence is the full run of `main` `22c3ea4` ([run 48563087304](https://github.com/KaririCode-PHP/parser/actions/runs/48563087304)); the six files are unchanged since.  
**Toolchain:** PHP 8.4.28 with PCOV, PHPUnit 11.5.56, Infection 0.35.10, pinned by `devkit.lock`.  
**Evidence table:** [`mutation-escaped-wave-4.csv`](mutation-escaped-wave-4.csv), one row per mutant: file, line (in the gate's source), mutator, mutated code, outcome and its evidence.

## 1. Scope

After wave 3, the six files with the most escaped mutants: 119.

| File | Escaped in the gate | Killed by a new test | Code removed | Defect fixed | Equivalent |
|---|---:|---:|---:|---:|---:|
| `src/Visitor/PrettyPrinter.php` | 21 | 16 | 4 | 1 | 0 |
| `src/Semantic/PartialMethodSignatures.php` | 21 | 14 | 1 | 5 | 1 |
| `src/Semantic/PhpSequentialArrayLiteral.php` | 20 | 13 | 0 | 0 | 7 |
| `src/Semantic/ArraySnapshot.php` | 19 | 5 | 4 | 0 | 10 |
| `src/Parser/Pratt/ExpressionParser.php` | 19 | 7 | 0 | 3 | 9 |
| `src/Parser/PhpParser.php` | 19 | 3 | 1 | 0 | 15 |
| **Total** | **119** | **58** | **10** | **9** | **42** |

The outcomes are those of waves 1 to 3. **Killed**: a test fails on the mutant; the table names it. **Removed**: the mutated code did nothing any input can observe and is gone, with the reason. **Fixed**: the mutant exposed a defect, now corrected, and the test of the correction kills what replaced it. **Equivalent**: no input can tell the mutant from the source, for the reason the table gives; an equal output on many inputs was evidence, never the reason.

## 2. Method

1. **The gate's settings, locally.** A worktree at the CI path, Infection per file with the gate's configuration on one PCOV coverage of the unit and integration suites. On the base it gave the gate's escaped set exactly for `PartialMethodSignatures`, `PhpSequentialArrayLiteral` and `ArraySnapshot`. For the other three it gave all but twelve: Infection 0.35.10 does not generate a `LogicalOr` mutant that joins two `instanceof` tests of one variable with `&&` (`PrettyPrinter.php` 822), and it skipped mutants whose covering tests took longer than the timeout on this host (`ExpressionParser.php` 1846, `PhpParser.php` 566, 568, 570, 612, 1647, 1757 and 1878). Those twelve were analysed by hand, and their gate hunks run against the full suites.
2. **Each mutant against the current source**, by its diff hunk (by its line where the hunk no longer applies), then the new tests run against it.
3. **Oracles.** Every expectation that says what PHP does comes from Zend: `php -l` of 8.4.28 locally, the fixtures CI checks against Zend 8.5 and 8.6 (`write-context-cases.php`, `php86-signature-cases.php`), and the shapes of nikic/php-parser 5.x, a parser generated from Zend's grammar (`PrecedenceConformanceTest`, `ConformanceCorpusRegressionTest`). The other expectations are documented contracts: the printer's layout, the limits of `PartialMethodSignatures`, `PhpSequentialArrayLiteral`, `ArraySnapshot` and the parser, and the budget's checkpoints.
4. **Differential probes.** The mutant and the source on the same inputs, by a digest of everything observable: the parser corpus (11,314 sources), the php-src 8.4.28 tests (21,216) and the packages (20,734), printed (`PrettyPrinter`) or parsed (`PhpParser`); heap states for `PhpSequentialArrayLiteral`; the budget's polls for `PartialMethodSignatures` and the parser. A difference became a test; no difference was only a pointer to look for the reason.
5. **Infection again** on the six files and on every other file the wave changed, and every survivor matched by mutator and diff against this record.

## 3. Changes to the source

### Defects fixed

| Where | Defect | Now |
|---|---|---|
| `ExpressionParser.php`, `BindingPower.php` | `++$x ** 2`, `--$x->y ** 2` and `$a = &$b ** 2` were rejected ("Cannot increment or decrement this expression", "Cannot take a reference to this expression"): the operand of prefix `++`, `--` and `&` was parsed at the binding power of unary operators, which took `**` and a postfix `++` into it. Zend compiles them as `(++$x) ** 2` and `($a = &$b) ** 2`; its grammar gives those operators a `variable`. | The operand is parsed at `BindingPower::PREFIX_VARIABLE`, where only dereferences bind. `$a = &$b++` and `++$x++` stay errors, as in Zend. Found while classifying `PrettyPrinter.php` 529. |
| `ExpressionParser.php`, `PhpParser.php` | Attributes before an operand other than a closure or an arrow function were accepted: `$y = #[A] $x;`, `#[A] f();`, `f(#[A] 1);`, `$y = #[A] static::$x;`, `$y = #[A] new class {};`. Zend's grammar has `attributes inline_function` only. An attributed statement gave its groups to the whole expression: `#[A] function () {} + 1;` printed as `#[A] (function () {} + 1);`, which Zend rejects. | Reported: "Expected 'function' or 'fn' after attributes, got …", and the recovered tree keeps the operand and the groups. An attributed statement gives the groups to the closure or arrow function that starts it, as an expression does; it prints as `(#[A] function () {} + 1);`. Found at `ExpressionParser.php` 830 and 831. |
| `ExpressionParser.php` | `new A(...)`, `new class(...) {}` and an attribute argument `(...)` were accepted. Zend rejects them at compile time: "Cannot create Closure for new expression", "Cannot create Closure as attribute argument". | Reported with Zend's messages, except in an operand Zend does not compile (`0 && new A(...)`). Found at `ExpressionParser.php` 557. |
| `PartialSignatureRules.php`, `PartialMethodSignatures.php` | The warning on a partial application that does not fit the signature named the target by its lowercase key (`app\models\post::make()`). | It names the declaring class and the method as declared (`App\Models\Post::Make()`), as Zend names them (`NoDiscardScope::declaredName()`). Found at `PartialMethodSignatures.php` 75. |
| `PrettyPrinter.php` | In strict mode an operator the printer has no symbol for printed `/* ? */`, a placeholder strict mode exists to refuse. | It is unprintable, as an unprintable node is: strict mode throws `ConfigurationException`, and otherwise `/* ? */` stands for it. Found at `PrettyPrinter.php` 862. |

### Code removed (10 mutants)

| File | Code | Why |
|---|---|---|
| `PrettyPrinter.php` | the `finally` that reset the depth after `print()` | `printFile()` and `print()`, the only entry points, set the depth to zero before they print; the depth a print leaves is never read. |
| `PrettyPrinter.php` | `array_values()` under `implode()` in `list()` | `array_map()` over one array keeps the order of its values, and `implode()` reads only values. |
| `PrettyPrinter.php` | the `BlockNode` and `ExpressionStmtNode` tests in `isStatement()` | Both classes are final and in the `Stmt` namespace, which the next test checks. |
| `PartialMethodSignatures.php` | the `self`/`parent`/`static` check and its `strtolower()` | The index holds no class or import of those names: the parser builds none. |
| `ArraySnapshot.php` | reading or writing the first candidate apart from the loop, which skipped it with `array_slice()` | One loop handles every candidate. |
| `PhpParser.php` | the cascade reset before type checking | `runSemantic()` resets the window before binding, and binding reads no token and opens none. |

## 4. Tests added

| Class or fixture | Covers |
|---|---|
| `MutationPrinterLayoutTest` | Indentation at depths zero and two: `catch` and `finally`, a braced namespace, members, attributes and hooks of a nested class; attributes inline on closures and anonymous classes; dereference chains without parentheses; `use ;` and the prefix operands of recovered trees, printed as parsed; an operator without a symbol, in both modes. |
| `MutationPartialSignatureEdgesTest` | Targets named as declared; which methods are resolved (visibility, abstract, the call's kind, declared twice); the parent chain at 256 classes and a cycle; the budget's polls per class searched and per member indexed. |
| `MutationSequentialLiteralEdgesTest` | The nesting limit (8) and the node limit (512) at their exact values; which writes and spreads are evaluated. |
| `MutationArraySnapshotEdgesTest` | The order a write at an unknown key leaves; absent keys dropped at 512 tree cells; a join that loses a referenced element; the precondition of a reference slot; shapes with as many different keys. |
| `MutationExpressionParserEdgesTest` | A placeholder beside a first-class callable or a rest placeholder, on the indexed and the streamed route; a variable variable nested past the limit; the spans of a spread and a yielded value in parentheses. |
| `PrecedenceConformanceTest` | 8 shapes (nikic/php-parser): `++`, `--` and `&` before `**`. |
| `write-context-cases.php` | 6 sources with Zend's verdict at 8.4, 8.5 and 8.6: the same, and `$y = &$v++`, `++$v++` and `[&$v ** 2]`, which Zend rejects. CI lints the 8.6 column with Zend 8.6. |
| `php86-signature-cases.php` | 4 partial applications of methods: a static method in another case, a method declared in another case, a trait method over a parent method, a constant holding an object. CI checks Zend 8.6. |
| `ConformanceCorpusRegressionTest`, `InvalidSyntaxTest`, `ExpressionGrammarContractTest` | Attributed closures inside larger expressions, accepted and reprinted to nikic's tree; attributes on a variable, a call statement, a static member, an argument and every other operand kind, rejected, with the groups kept; first-class callables of a `new` and as an attribute argument, rejected, and in decided operands, accepted; a return type cut off by the end. |
| `ChainLimitTest`, `BudgetAccountingContractTest`, `MutationPrinterDispatchTest` | A chain abandoned inside a reference, reported once; the checkpoints of references and of 1,100 declared functions; the coalesce symbol. |

`ExpressionGrammarContractTest` held that `$y = #[A] $x` and 31 other attributed operands parse without an error. Zend rejects each; the test now expects the error and the kept groups.

## 5. Equivalent mutants (42)

Grouped by reason; each row of the table gives its own.

- **Keys read, values not** (8): `array_key_first()` reads the key of a one-element array (`ArraySnapshot.php` 63, 385, 465, 562); the absent and optional key sets and `$seen` are read only through `isset()`, counts and keys (`ArraySnapshot.php` 637, 696, 705; `PartialMethodSignatures.php` 69).
- **Fast paths** (13): an identity check before a comparison that holds for a snapshot and itself (`ArraySnapshot.php` 726); a pending-write check that the node count makes anyway (`PhpSequentialArrayLiteral.php` 80); the lone type atom `parseTypeUnion()` builds the same way (`PhpParser.php` 566 twice, 570); the early returns of `parseAttributeGroups()` and `parseModifiers()`, whose loops return the same (612, 1878); the indexed route, which the probe declines at the first token, replaying the stream instead (405, four mutants); `retainHistory`, which only frees tokens the parser never reads again (388); and `??=` on a span that depends only on its handle (`ExpressionParser.php` 502).
- **Guards that always hold** (6): a node holds a snapshot only if its type holds arrays (`ArraySnapshot.php` 294); `parseShortCircuit()` runs only for the kinds it maps (`ExpressionParser.php` 1593); `parseArgument()` runs only before the Eof, so every offset it checks is set (1846, three mutants); `kinds[$position + 2]` is unset only after the Eof (`PhpParser.php` 568).
- **Arithmetic that cannot change the result** (6): a scalar element adds no level (`ArraySnapshot.php` 312); the larger of two equal counts (`ExpressionParser.php` 355); no operator binds at the power of `clone` (496); a depth counter that only exits early, under `ArraySnapshot::write()`'s own limit (`PhpSequentialArrayLiteral.php` 41, 204 twice).
- **A set read as a set** (3): `$writes` is read only by key (`PhpSequentialArrayLiteral.php` 73); a written local is read as its own target, so the default never applies (109, twice).
- **Flags that only skip work** (3): the PHP 8.6 syntax flag lets an unbudgeted parse for 8.5 or earlier skip a walk that reports only what it finds; `a && b` implies `a || b`, so the mutant only walks more (`ExpressionParser.php` 1344, `PhpParser.php` 1757, 2029).
- **Reading the same token** (1): `reread()` is the token `accept()` just read (`ExpressionParser.php` 1307).
- **Timing** (2): the Optimize timing is wall-clock and fixed by no contract (`PhpParser.php` 321, twice; [4676ef0](mutation-undecided-record-4676ef0.md) classified the same mutants so).

## 6. Found and left

- **Dereferences Zend's grammar does not allow.** The parser accepts a call, a subscript, `->`, `?->` or `::` after a closure (`function () {}()`, `static function () {}->p`, `#[A] function () {}()`), a `match` (`match (1) { default => 1 }()`), `isset()`, `empty()`, `exit()`, a magic constant called (`__FUNCTION__()`) and an integer called (`1()`). Zend rejects each: `inline_function`, `match` and those constructs are no `callable_expr` or `array_object_dereferenceable`. A conformance defect of the same class as the attributes above, found by the same probes; it stays open under P0-PHP85 in the ledger and is the next change. *Fixed by the change after this record:* the parser checks the operand of each dereference against Zend's grammar ([ADR-001](../ADR/ADR-001-pratt-tdop-expression-engine.md#amendment--operands-of-prefix-variables-and-dereferences-2026-12-10)), pinned by Zend's verdicts on 381 sources (`tests/Fixtures/dereference-cases.php`). It also reports Zend's "Illegal class name" where Zend folds the class into a value that is no string, which turns four php-src tests the parser accepted into rejections (`bug69805`, `bug77530`, `invalid_const_class_name`, `oss_fuzz_59764`); the ledger keeps what it leaves to Zend's constant folding.
- **The conformance report.** [`conformance.md`](conformance.md) says every invalid source the parser accepts is a compile-time check. The defects above were syntax, and no php-src test or package of the corpus holds one; the report itself is unchanged until the next run of `tools/quality/conformance.php`.

## 7. Results

Infection, per file, before and after, on the CI path with the gate's settings (local host, two threads):

| File | Mutants | Escaped | MSI |
|---|---|---|---|
| `PrettyPrinter.php` | 1,378 → 1,371 | 20 → 0 | 98.55 % → 100 % |
| `PartialMethodSignatures.php` | 75 → 75 | 21 → 1 | 72.00 % → 98.67 % |
| `PhpSequentialArrayLiteral.php` | 109 → 115 | 20 → 9 | 81.65 % → 92.17 % |
| `ArraySnapshot.php` | 433 → 426 | 19 → 10 | 95.61 % → 97.65 % |
| `ExpressionParser.php` | 924 → 961 | 18 → 9 | 97.96 % → 99.02 % |
| `PhpParser.php` | 1,080 → 1,079 | 9 → 8 | 99.14 % → 99.23 % |

The counts before are the local ones: the twelve mutants of section 2 that this host does not run are not in them. After, every survivor is a mutant this record classifies as equivalent, except two the new coverage generated in `PhpSequentialArrayLiteral.php`, on lines no test reached before:

- **Line 70, `ReturnRemoval`**, the early return of `footprint()` on a write it cannot target: equivalent. The mutant records the write under the key `''`, which no read matches, so the footprint is false, not null. Without the order proof `evaluate()` then returns null, as the original does; with it, `literal()` reaches that assignment and returns null too, through `assignment()`, which rejects the same target, or through `PhpArrayValues`, which evaluates no expression holding an assignment.
- **Line 135, `ReturnRemoval`**, the depth check of `literal()`: equivalent, for the reason of lines 41 and 204: `ArraySnapshot::write()` refuses the deeper snapshot at the same element.

Locally Infection skipped 42 mutants of `ExpressionParser.php` and 35 of `PhpParser.php` whose covering test classes take longer than the timeout together on this host; none is on a line this wave changed. The other files the wave changed: `PartialSignatureRules.php` 11 → 6 escaped (its five message mutants of line 118 are killed by the naming tests; the six left are the gate's, outside this wave), `NoDiscardScope.php` 0 → 0, `BindingPower.php` 0 → 0. The mutants of the new code are killed, three of them by rows added for them: the two of the token an attributed statement's `static` is reported at (`ExpressionParser::parseAttributedStatement()`), and the swapped branches of `attributed()`, which gives a statement's groups to its closure or arrow function.

## 8. Validation

Locally, on the CI path:

| Check | Result |
|---|---|
| Unit, integration and conformance suites | 4,021 tests, 175,019 assertions, all pass; 48 skipped, the Zend 8.6 differential of each PHP 8.6 lint case, which this host cannot run |
| PHPStan, Psalm | No errors |
| Documentation checks, secret scan | Pass; no finding |
| Code style (`kcode cs:fix --check`) | None to fix |
| Complexity budgets (`composer complexity`) | 2,617 methods within budget and the 38 accepted breaches of `main` |
| Selective mutation, as the pull request's lane runs it | 199 mutants on the changed lines of the eight changed files, all killed; the guard passes |
| Output of `main` against the change | The parser corpus (11,314 sources), the php-src 8.4.28 tests (21,216) and the packages (20,734), parsed alone, with the semantic passes at 8.4, 8.5 and 8.6, lexed, and printed, comparing the tree, every diagnostic, the tokens and the printed source. No package differs, and nothing differs lexed or printed. Five php-src tests differ in every parsing mode, and Zend rejects each: `first_class_callable_008`, `_011`, `_assert2` and `_assert3` ("Cannot create Closure for new expression", "… as attribute argument"; `php -n -l`), which the parser accepted, and `attributes/019_variable_attribute_name`, rejected before and now with one more cascade. Fourteen corpus sources differ, all attributes before an operand other than a closure: four the parser accepted and Zend rejects (`yield#[A]from;`, `#[Attr] $e = …`, `#[Example] $x;`, `#[A] /** … */ $x;`), and ten it rejected already: seven now report the attribute error first, three one more cascade. At 8.6, five more: the partial-application warnings of `php86-signature-cases.php`, which name the target as declared. |
| Instruction gate (ADR-021) | Run by the pre-push hook; recorded in the ledger |

## 9. Reproduction

As for [wave 1](mutation-escaped-record-wave-1.md#9-reproduction), with `--filter` naming each file of this wave. The gate evidence is the `shard-*` artifacts of run 48563087304.
