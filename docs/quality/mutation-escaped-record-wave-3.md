# Escaped mutants, wave 3

**Status:** wave 3 of the classification of the gate's escaped mutants. The certification stays open: 801 escaped mutants of the gate are outside waves 1 to 3.  
**Date:** 2026-12-10.  
**Base:** `955e91a3645f3f8839e04a02a3e821520b198463` (merge of #220). The gate evidence is the full run of `main` `22c3ea4` ([run 48563087304](https://github.com/KaririCode-PHP/parser/actions/runs/48563087304)); the six files are unchanged since, and on the base Infection gives the gate's escaped set for each of them exactly.  
**Toolchain:** PHP 8.4.28 with PCOV, PHPUnit 11.5.56, Infection 0.35.10, pinned by `devkit.lock`.  
**Evidence table:** [`mutation-escaped-wave-3.csv`](mutation-escaped-wave-3.csv), one row per mutant: file, line (in the gate's source), mutator, mutated code, outcome and its evidence.

## 1. Scope

After wave 2, the files with the most escaped mutants: six, as the last three tie at 23, 147 mutants.

| File | Escaped in the gate | Killed by a new test | Code removed | Defect fixed | Equivalent |
|---|---:|---:|---:|---:|---:|
| `src/Semantic/Inheritance/Variance.php` | 28 | 17 | 3 | 1 | 7 |
| `src/Semantic/LexicalContextBuilder.php` | 26 | 22 | 2 | 0 | 2 |
| `src/Semantic/Inheritance/DefaultValue.php` | 24 | 8 | 8 | 4 | 4 |
| `src/Semantic/NominalTypeResolver.php` | 23 | 14 | 6 | 0 | 3 |
| `src/Semantic/ReceiverMethodExecution.php` | 23 | 16 | 0 | 0 | 7 |
| `src/Semantic/PhpArrayValues.php` | 23 | 18 | 0 | 0 | 5 |
| **Total** | **147** | **95** | **19** | **5** | **28** |

The outcomes are those of waves 1 and 2. **Killed**: a test fails on the mutant; the table names it. **Removed**: the mutated code did nothing any input can observe and is gone, with the reason. **Fixed**: the mutant exposed a defect, now corrected, and the test of the correction kills what replaced it. **Equivalent**: no input can tell the mutant from the source, for the reason the table gives; an equal output on many inputs was evidence, never the reason.

## 2. Method

1. **The gate's settings, locally.** A worktree at the CI path, Infection per file with the gate's configuration on one PCOV coverage of the unit and integration suites. On the base it gave the gate's escaped set exactly, mutator by mutator and diff by diff, for all six files.
2. **Each mutant against the current source**, by its diff hunk (by its line where the hunk no longer applies), then the new test classes run against it.
3. **Oracles.** Every expectation that says what PHP does comes from Zend: `php -l` of 8.4.28 locally, and for 8.5 and 8.6 the fixtures CI checks against each binary (`inheritance-cases.php`, columns 8.4, 8.5 and 8.6; `php86-lint-cases.php`). `ConstantExpressionClassReferenceTest` holds Zend 8.4.28's first error for each of its sources and checks the installed Zend 8.4 or 8.5 against it. The other expectations are documented contracts: the work, depth and path limits of `ReceiverMethodExecution`, the limits of `LexicalContextBuilder` and `ArraySnapshot`, and the states of the heap analysis.
4. **Differential probes.** For `PhpArrayValues`, the mutant and the source called directly on heap states the analysis builds; for `DefaultValue`, the printed defaults of the source and of Zend on the inheritance fixtures.
5. **Infection again** on the six files and on every other file the wave changed, and every survivor matched by mutator and diff against this record.

## 3. Changes to the source

### Defects fixed

The mutants pointed at code that disagreed with Zend. Each source below has Zend 8.4.28's verdict; CI checks 8.5 and 8.6.

| Where | Defect | Now |
|---|---|---|
| `DefaultValue.php`, `long()` | A folded float of exactly -2^63 printed `<expression>`; Zend folds it to an integer (`ZEND_DOUBLE_FITS_LONG()`). | The range is bounded on both sides: -2^63 included, 2^63 not. |
| `DefaultValue.php`, `numeric()` | A numeric string with leading zeros or a form feed near `PHP_INT_MAX` became a float; Zend's `is_numeric_string()` gives an integer. | PHP converts it with unary plus, which Zend compiles to a multiplication by 1, so `"-0.0" * 1` stays -0. |
| `DefaultValue.php`, class constants | A class named by a string (`'C'::class`, `'\C'::X`) or by an expression that folds into one (`('A' . 'B')::X`, `(true ? 'A' : 'B')::X`) printed `<expression>`. | It prints as Zend does: `'C'`, `C::X`, `AB::X`, `A::X`. |
| `DefaultValue.php`, strings | A nowdoc default printed its raw lexeme, a heredoc one `<expression>`. | Both print their value, without the closing marker's indentation (`StringInterpolation::docValue()`). |
| `ConstantExpressionRules.php` | Accepted what Zend rejects in a constant expression: `static::class`, `(expression)::class`, a number as a class (`(1)::class`), `static::X`, `self`, `parent` and `static` where no class scope is active or the class has no parent, `instanceof`, and backtick strings. | Rejected with Zend's message, where Zend knows the scope (zend_compile_const_expr_class_name(), zend_compile_const_expr_class_const(), zend_ensure_valid_class_fetch_type()). A string, or literals joined with `.`, still names a class, as Zend folds them while it parses. |
| `Variance.php`, `UserClasses.php` | A set hook typed `callable` took a Closure as callable on every version; before PHP 8.5 a class Zend links while it compiles was left for run time. | `UserClasses::pendingSetCheck()` passes the target version's rule; the default is gone. |

### Code removed (19 mutants)

| File | Code | Why |
|---|---|---|
| `Variance.php` | `intersectionCovariant()` | It returned the status of `intersectionSubtypeOfType()` in every case; `covariant()` returns that status directly. |
| `LexicalContextBuilder.php` | `NodeKind::Method` and `NodeKind::Namespace_` among the unsupported scopes | A method reaches the builder through `method()` only, a namespace through `entry()` only; neither nests in a statement. |
| `DefaultValue.php` | the guards of shifts past 63 bits | PHP shifts as Zend does: to 0, or to -1 for a negative number shifted right. |
| `DefaultValue.php` | the start index of the list of nulls | Only whether a folded array is empty shows; `array()` collects one null per element. |
| `DefaultValue.php` | the `static` arm of `X::class` | `static::class` is now a compile error in a constant expression, so no linked class holds it. |
| `DefaultValue.php` | the fallback of `integer()` | `IntegerLiteralValue::parse()` returns null only for a literal the lexer rejects, and a class holding one is not linked; it is an `assert()`. |
| `NominalTypeResolver.php` | the depth and part bounds of `atom()`, and its depth parameter | `accepts()` runs `supportedType()` on the whole type first, which counts both, so they never fired. |

## 4. Tests added

| Class or fixture | Covers |
|---|---|
| `MutationVarianceEdgesTest` | A set hook typed `callable` with a Closure at 8.4, 8.5 and 8.6. |
| `MutationLexicalContextEdgesTest` | The depth limit at its exact value for a statement, a class constant and a function body; the node limit; an import conflict; the eight scopes that get no site, and the site after each. |
| `MutationDefaultValueEdgesTest` | `__DIR__` and `__FILE__`, which a parser cannot fold, print `<expression>`. |
| `MutationNominalTypeEdgesTest` | Each built-in type against the index; an empty part in a union. |
| `MutationReceiverExecutionEdgesTest` | The work budget at its exact value, on a straight and on a conditional path; the pending-path and depth limits; recursion; an empty statement inside a body; what the interpreter cannot follow; a static call's arguments by position; the result of a static call, which cannot throw. |
| `MutationArrayValuesEdgesTest` | The nesting limit at its exact value; implicit keys; values that are neither literals nor locals; an object that may alias anything; reads through tracked arrays and arrays with references; access paths; finite keys; reference sources. |
| `ConstantExpressionClassReferenceTest` | 62 sources with Zend 8.4.28's first error, or none: `self`, `parent` and `static` in each owner (functions, closures, arrow functions, methods, traits, interfaces, enums, attributes, constants, properties), strings and literals joined as classes, numbers, expressions, `instanceof` and backticks. The installed Zend 8.4 or 8.5 must report the same. |
| `MutationInterpolationEdgesTest` | A heredoc indented past PCRE's quantifier limit (section 8). |
| `inheritance-cases.php` | 27 sources (480 → 507) with Zend's first error at 8.4, 8.5 and 8.6: 11 for printed defaults (the long range, numeric and negative-zero strings, strings in bitwise operations, arrays, shifts, string and folded class names, heredocs and nowdocs, indented, with CRLF), 4 for class references and `instanceof` in defaults, and 12 for variance (`mixed`, `void`, variadics, DNF and intersection types, `callable`, unknown and same-named classes). The 8.4 column is that of `php -l` of 8.4.28. |
| `php86-lint-cases.php` | 18 cases (30 → 48) for class references and operations in constant expressions, checked by CI against Zend 8.6. |

## 5. Equivalent mutants (28)

Grouped by reason; each row of the table gives its own.

- **Arithmetic that cannot change the result** (5): `floor()`, `ceil()` and `round()` agree on a float exactly when it is an integer (`DefaultValue.php` 266, twice); `$a <=> $b` is 0 exactly when `$b <=> $a` is (370); a type mask is only tested against `OBJECT`, `CALLABLE` and `STATIC`, so its `NULL` bit never shows (`Variance.php` 259, 350).
- **Clearing a flag that is not set** (2, `Variance.php` 160): `$added &= ~STATIC` changes nothing when `$added` holds no `STATIC`, and `permitsSelf()` only reads the class table.
- **A loop that mirrors Zend's** (3, `Variance.php` 177 twice, 181): an index outside the parameter list stands for the variadic ones, which another index compares too; once the parent has no parameter at an index, it has none later, so `break` skips what `continue` skips.
- **Limits far away** (2, `LexicalContextBuilder.php` 92): a use statement is at most three levels deep, against a limit of 64.
- **Reserved names** (3, `NominalTypeResolver.php` 170): without its arm, `void`, `never` or `callable` falls to the class lookup, and no class has a reserved name.
- **Budget accounting** (3, `ReceiverMethodExecution.php` 63, 75, 115): every unit those checks spend is followed by another the interpreter charges, so a budget that reaches 0 there fails at the next unit either way.
- **Summaries that cannot say more** (3, `ReceiverMethodExecution.php` 285, 295, 304): every summary `AutomaticFunctionEffects::infer()` returns has `mayThrow` false; the parameters `captureNested()` accepts are none by reference, so no replacement, and no producer sets `exposes`; the returned cell is always captured and typed within the summary.
- **Values nobody reads** (2): `isset()` on an entry set to `false` (`ReceiverMethodExecution.php` 67); the value of the one-element array whose key `array_key_first()` reads (`PhpArrayValues.php` 182).
- **A depth counter that only exits early** (4, `PhpArrayValues.php` 28, 43 twice, 60): `ArraySnapshot::write()` refuses a snapshot deeper than its limit, and a literal nested past the counter always builds one, so a looser counter returns null at the same element. The parser bounds the nesting the walk sees (1,024).
- **An operator no linked class holds** (1, `DefaultValue.php` 211): every binary operator of a constant expression is in one of the three folded groups except `|>` and `instanceof`, which are now compile errors there.

## 6. Found and left

- **Class parts Zend folds and `DefaultValue` does not.** `(self::Y)::X` and `(['A'][0])::X` print `<expression>`; Zend prints the class they fold into. Bare `true`, `false` and `null` are class names to Zend (`true::X` prints `N\true::X` in namespace `N`); `DefaultValue` prints `<expression>`, as before.
- **Dynamic class names in `X::NAME`.** Zend rejects `(C)::X`, `$x::X` and `(C::Y)::X` ("Dynamic class names are not allowed in compile-time class constant references"), and a part that folds into no string, such as `(1 + 2)::X` ("Illegal class name"). The parser accepts them, or reports `$x::X` as an invalid operation; a string naming `static` is accepted too. Zend checks constant expressions against an allowlist; the parser, against a list of what to reject.
- **Defaults a parser cannot print.** `__DIR__` and `__FILE__` print `<expression>`; Zend prints the path. Comparing an array with a scalar (`[] == 1`) prints `<expression>`; Zend prints `false`.
- **A backtick in a constant expression.** From PHP 8.5 the parser reports the backtick's deprecation beside the error; Zend rejects the constant expression before it compiles the backtick, and reports the error alone. The parser does not know, while it parses, that an expression is a constant one; the semantic passes reject it. `ConstantExpressionClassReferenceTest` and `php86-lint-cases.php` hold the verdict, without the deprecation.
- **Property hooks.** Set-hook variance decided by class types is not reported (php-src `set_value_parameter_type_variance_003`), and four hook messages differ from Zend 8.4.28's: a readonly hooked property, a by-reference get hook of a backed property with a set hook, a hook body, and set-hook variance. These stay under P0-PHP85.
- **Mutants the gate never generated.** Infection mutates covered lines only. The new tests reach lines no test reached, and three escaped mutants appear in `ReceiverMethodExecution.php`: line 84, `continue` turned to `break` after an empty statement, killed by `testAnEmptyStatementDoesNotEndTheBody`; and line 296, two `LogicalOr` mutants of the guard of `staticResult()`, equivalent for the reason of line 295: a summary reaching it has no replacement, does not expose, and accepts its argument.

## 7. Results

Infection, per file, before and after, on the CI path with the gate's settings (local host, two threads):

| File | Mutants | Escaped | MSI |
|---|---|---|---|
| `Variance.php` | 262 → 255 | 28 → 7 | 89.31 % → 97.25 % |
| `LexicalContextBuilder.php` | 129 → 131 | 26 → 2 | 79.84 % → 98.47 % |
| `DefaultValue.php` | 435 → 417 | 24 → 4 | 94.48 % → 99.04 % |
| `NominalTypeResolver.php` | 152 → 141 | 23 → 3 | 84.87 % → 97.87 % |
| `ReceiverMethodExecution.php` | 171 → 181 | 23 → 9 | 86.55 % → 95.03 % |
| `PhpArrayValues.php` | 188 → 189 | 23 → 5 | 87.77 % → 97.35 % |

Every survivor is a mutant this record classifies as equivalent. The other files the wave changed keep the escaped mutants of the base and gain none: `ConstantExpressionRules.php` 9 → 8, `StringInterpolation.php` 22 → 20, `TypeDeclarationRules.php` 3 → 3, `UserClasses.php` 19 → 19, `PhpTypeChecker.php` 40 → 40. The pull request's selective lane, run locally on the changed lines of all nine files, mutates 236 and leaves 3, all recorded: `DefaultValue.php` 266 twice, and a `ConstantExpressionRules.php` mutant of the base on a match the wave extended.

## 8. Corrections to earlier waves

Wave 1 recorded the `CastString` mutants of `StringInterpolation.php` lines 471 and 474 as equivalent: "`preg_replace()` of a string with a valid pattern returns a string". The pattern, `[ \t]{0,n}` with `n` the closing marker's indentation, does not compile past 65,535 characters, the limit of a PCRE quantifier. On such a heredoc `preg_replace()` returned null with two warnings, and the cast turned the part's text into an empty string: `<<<EOT` with 70,000 characters of indentation lost every literal part. Zend accepts the source and keeps the text. The indentation is now dropped line by line, without a pattern, by the same helper as `docValue()`; `testAHeredocIndentedPastPcresQuantifierLimitKeepsItsText` fails on the base and passes now. The two rows of the [wave 1 table](mutation-escaped-wave-1.csv) read "fixed", and the evidence of line 516 names `octdec()`, which it described as `hexdec()`.

## 9. Validation

Locally, on the CI path:

| Check | Result |
|---|---|
| Unit, integration and conformance suites | 3,956 tests, 173,957 assertions, all pass; 48 skipped, the Zend 8.6 differential of each PHP 8.6 lint case, which this host cannot run (30 on `main`, plus the 18 new cases) |
| PHPStan, Psalm | No errors |
| Documentation checks, secret scan | Pass; no finding |
| Code style (`kcode cs:fix --check`) | None to fix |
| Complexity budgets (`composer complexity`) | 2,611 methods within budget and the 38 accepted breaches of `main` |
| Output of `main` against the change | The parser corpus (11,314 sources), the php-src 8.4.28 tests (21,216) and the packages (20,734), each with the semantic passes at 8.4, 8.5 and 8.6, comparing the tree and every diagnostic: five php-src sources differ, in all three modes, and Zend rejects each (`class_name_as_scalar_error_001` to `_003`, `class_on_expression_in_constant_expression`, `constant_expressions_static_class_name_error`). The parser accepted them; it now reports Zend's message for each. |
| Instruction gate (ADR-021) | Passed at `6a9d4d7`: 0.6741 on nikic/php-parser's `lib`, 0.6731 on Symfony and 0.6774 on the package's own `src` (wave 2: 0.6741, 0.6734 and 0.6774) |

## 10. Reproduction

As for [wave 1](mutation-escaped-record-wave-1.md#9-reproduction), with `--filter` naming each file of this wave. The gate evidence is the `shard-*` artifacts of run 48563087304.
