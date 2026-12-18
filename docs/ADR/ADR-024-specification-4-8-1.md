# ADR-024: KaririCode Specification 4.8.1 in 5.0.0

## Status

Accepted: PR #271, 5.0.0, 2026-12-18.

## Date

2026-12-18

## Context

4.15.0 declared KaririCode Specification 4.6.0 and ran KaririCode Devkit
1.8.0 in CI. Specification 4.8.1 adds rules this package did not meet,
measured on the tree of PR #271 before this decision:

- **§8.4 (E-073):** `ConfigurationException` carried three codes, 9900,
  9990 and 9991, and was built through the public constructor it inherits.
  `ResourceExhausted`, the internal signal that unwinds a parse, had a
  public one too.
- **§18 (E-089):** six names contradicted their declarations:
  `ResourceLimits::$isCancelled` holds a closure, two private methods of
  `CompileTimeLinker` named as questions return an `InheritanceStatus`,
  and three of `Inheritance` and `UserClasses` named as setters return
  values; the "set" there is the set hook or the set visibility of a
  property.
- **§29.1 (E-077):** 30 inline `@var` tags and 19 `assert()` calls
  overrode what the analysers infer, with no reason beside them.
- **§13.3 (E-080):** `kcode perf:audit` reported 13 loops that rebuild the
  array they accumulate into with the spread operator (KC-PERF-007) and
  one `array_unshift()` on the array a loop keeps (KC-PERF-004).
- **§19.8 (E-091):** 1,595 test methods were named with the `test`
  prefix.

The folders of `src/` had already moved to the structure of §31 on the
same branch, a break that makes this release a major one. The move left
the pattern of the syntax pass in `ArfaConformanceTest` on `Lexer/`,
`Token/` and `Parser/`, so the §30 erratum of ADR-022 matched no file,
and the branch had named the 352 calls the erratum keeps positional. A
steady pass of the parser-nikic/opcache lane then ran 504.1 M
instructions against main's 487.7 M (+3.36 %; Valgrind on PHP 8.4.28,
both trees measured in one environment), most of the difference in
`zend_handle_named_arg()` and the send handlers of named arguments: PHP
resolves a name at run time when it cannot know the callee as it
compiles the file.

## Decision

- **One final class per failure.** `DuplicateGrammarException` (9900),
  `MissingStatementContextException` (9990) and `UnprintableNodeException`
  (9991) are final, on kariricode/exception's Configuration base, with a
  private constructor that fixes the code and one named constructor each;
  the grammar identifier and the node kind are typed data, quoted in the
  message. `ConfigurationException` becomes the interface they implement,
  so a `catch` of it keeps working. `ResourceExhausted` has a private
  constructor.
- **Names that keep their promise.** `$isCancelled` is
  `$cancellationProbe`; the private helpers are `earlyBindStatus()`,
  `earlyBindMethodsStatus()`, `writeAccessError()`, `hookVarianceError()`
  and `hookParameterVariance()`, their docblocks still naming the Zend
  functions they follow.
- **Overrides with their reason.** The four inline `@var` tags that hid
  nothing are removed. Each other override says, beside it, the limit it
  works around: a value read from Node's attribute bag, which holds
  `mixed`; the class-keyed dispatch table of the type checker, which no
  analyser follows; state an earlier visit sets; a loop's accumulator that
  starts as null, whose type Psalm loses; and the type arguments of
  `new WeakMap()` and `new SplObjectStorage()`, which PHP cannot write. The
  `assert()` calls stay: production runs with `zend.assertions=-1`, where
  they cost nothing, on the hot paths ADR-021 locks.
- **Appends in place.** The fourteen loops use `array_push()` or `[]`; the
  one that prepended collects in order and reverses once.
- **Test names.** Every test carries `#[Test]` and keeps its words without
  the prefix; `tests/Conformance/TestNamesTest.php` and
  `ExceptionShapeTest.php` keep §19.8, §8.4 and §18 on every run. The
  escaped-mutant records of `docs/quality` keep the names their runs
  printed.
- **ADR-022 keeps its scope.** The pattern of the syntax pass reads
  `Core/Lexer`, `Core/Token` and `Core/Parser`; the 352 calls pass their
  arguments by position again, as on main, and the 13 calls main names
  keep their names. `NamedArgumentsTest`, which the move had added and
  which named every call, is gone: `ArfaConformanceTest` checks §30 with
  the erratum, as before. The steady pass runs 487.8 M instructions,
  +0.014 % against main.
- **Devkit 1.9.0.** Every workflow installs the 1.9.0 PHAR, checked
  against its SHA-256, and `composer.json` declares 4.8.1.
- **The stable API across the major.** `tools/quality/public-api.php
  compare` takes the namespace moves of §31 and the renames above as an
  argument: it rewrites the 4.15.0 snapshot through them, compares as
  before, and fails on any break not listed.

## Consequences

### Positive

- Every failure of the package names one rule, and its data is typed.
- The analysers' blind spots are written where they are, so a reader knows
  what a tag or an assertion stands for.
- The audit of §13.3 reports nothing, and the gates of 4.8.1 run on every
  push.
- The instruction lane stays where main left it: the major moves and
  renames cost a parse nothing.

### Negative

- A consumer that builds `ConfigurationException`, or passes
  `isCancelled:` to `ResourceLimits`, changes that code (UPGRADING.md).
- 247 test files changed their method names, so the history of a test is
  traced across this commit.
- Without the common `test` prefix, the filter of covering tests that
  Infection falls back to for a mutant of the semantic engine takes PHPUnit
  about three times as long; the full mutation gate's aggregate budget
  goes from 3,600 to 4,500 runner-seconds (ADR-017).

## Alternatives Considered

- **Removing the `assert()` calls in favour of runtime checks:** they would
  cost a branch per visited node on the paths ADR-021 measures; rejected.
- **Typed accessors for the attribute bag:** the bag is the AST's
  extension point (SPEC-001); a typed layer over it is a change of its own,
  not of this conformance release.
- **A perf:audit baseline for the fourteen loops:** each had a remedy of
  one line.

## References

- KaririCode Specification 4.8.1 §8.4, §13.3, §13.4, §18, §19.8, §29.1, §30, §31;
  errata E-073, E-077, E-080, E-089, E-091, E-093.
- ADR-011; ADR-019; ADR-021; ADR-022.
- PHP 8.4.28 source, `Zend/zend_compile.c`: `zend_compile_args()` turns
  a name into a position only when it knows the callee, which
  `zend_compile_method_call()` knows for a private or final method of the
  class declared above the call, and `zend_compile_new()` never knows.
- PHPStan 2.3.7, `src/Command/AnalyseCommand.php` (no inline `@var` or
  `assert()` to override an inferred type).
