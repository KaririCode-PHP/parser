# ADR-016: Write Contexts and Compile-Time Deprecations, by Target Version

## Status

Proposed — pending review in the pull request that introduces it.

## Date

2026-12-03

## Context

PHP 8.6 lets a program write a property of an object a constant holds
(RFC [const_object_property_write](https://wiki.php.net/rfc/const_object_property_write)):
`CONFIG->debug = true` compiles on 8.6 and fails on 8.5 with "Cannot use
temporary expression in write context". The parser could not model the
change: it checked only that a direct assignment target was a variable or
a list. Every other write it accepted — `"s"[0] = 1`, `f() = 1`,
`$o?->p = 1`, `unset(C[0])`, `$y = &C`, `f(&$x)`, `[] = $a`,
`isset(f())` — and a differential against Zend 8.4, 8.5 and 8.6 on
1,562 write sources found 2,477 verdicts the parser accepted and Zend
rejected, none the other way round.

Zend also raises deprecations while it compiles a source (E_DEPRECATED
at compile time): PHP 8.6 deprecates returns from `finally`, values
returned from or yielded in constructors and destructors, nullable
`__debugInfo()` return types, the names `readonly`, `let` and `is`, and
class constants called `namespace`; PHP 8.5 the backtick operator,
non-canonical casts and `case X;`; earlier versions, still raising,
implicitly nullable and required-after-optional parameters, `_` as a
class name and `${}` interpolation. The parser raised none of them.

The checks had to keep what ADR-013 and ADR-014 guard: no extra token
read (each read counts toward a budgeted parse's checkpoints), no walk
of the whole tree on the hot path, and syntax diagnostics that do not
depend on the target version, since the AST cache keeps a tree across
targets.

### Prior Art

- php-src `Zend/zend_compile.c`: `zend_ensure_writable_variable()`,
  `zend_can_write_to_variable()`, `zend_verify_list_assign_target()`,
  `zend_compile_list_assign()`, the temporary check of
  `zend_compile_var_inner()`, `zend_compile_closure_uses()`; the
  grammar's `variable`, `ampersand variable` and `foreach_variable`.
- nikic/php-parser checks none of these: it is a parser, not a compiler.
- ADR-013 (budgets), ADR-014 (indexed path), ADR-015 (comments).

## Decision

1. `WriteTargets` mirrors Zend's checks as pure functions over the tree:
   for a target and a `WriteKind` (assignment, compound or increment,
   `??=`, unset, the source of `= &`, a `&` array element, a list
   element) it returns Zend's message, or the feature only PHP 8.6
   accepts: a property of an object a constant holds, or a write
   through the result of an assignment.
2. `WriteContext`, one per parser, checks each write when its target is
   complete: assignment, `++`/`--`, unset, foreach keys and values,
   destructuring lists (empty lists, spreads, keyed and unkeyed entries,
   holes in keyed lists, `[]` mixed with `list()`), closure uses,
   `global`, `static` and `isset()`. A `&` operand, an append and a
   `list()` literal wait, in one map keyed by object id, for the
   construct that takes them; the parser tests the map for emptiness
   before it calls in, and at the end of each statement asks the context
   to settle what is left. No check reads a token.
3. `& variable` ends its operand: no operator applies to it, so
   `$a = &$b + 1` adds to the assignment, as PHP's grammar has it, and
   `yield &$x` is `(yield) & $x`.
4. The writes only PHP 8.6 accepts are noted on the root of the tree
   (`php86Writes`); `Php85CompatibilityRules::checkWrites()` reports
   them for Php84 and Php85 as "… requires PHP 8.6".
5. `Deprecations` notes each compile-time deprecation with the version
   that deprecates it, when the construct is complete: a parameter list
   with a default, a reserved class, function or import name (the
   parser compares the lowercase name with the reserved ones before it
   calls in), a member, a return, a yield, a cast token, a case
   separator, a finally block (its returns, short of nested functions,
   classes and finally blocks) and an interpolation. The parser enters
   the body of each class-like declaration (its kind and qualified name
   name the members' notes) and of each constructor and destructor, and
   clears that state for a function nested in one, so that members,
   returns and yields are noted as they are parsed, without a walk. The
   notes ride on the root (`deprecations`); the parser reports, as
   `DEPRECATED_SYNTAX` warnings, those the target version has.
   `(unset)` is an error, as since PHP 8.0.
6. Parameter comments follow PHP 8.6's `ReflectionParameter::getDocComment()`
   (amendment to ADR-015): a parameter also claims the comments between
   its parts and after it up to its separator or hook list.
7. `KaririCodeCacheBridge` moves external entries to `ast-v4`.

## Consequences

### Positive

- Every target version agrees with Zend on the 827 write sources of
  `tests/Fixtures/write-context-cases.php` and on the 139 deprecation
  sources of `tests/Fixtures/deprecation-cases.php`, recorded from Zend
  8.4.28, 8.5.13 and 8.6.0; the installed Zend lints both sets again in
  the 8.4 and 8.5 jobs, and the Zend 8.6 job runs the 8.6 columns.
- The 1,562-source differential agrees on 4,637 of 4,686 verdicts; on
  9,119 valid files of the devkit's vendor tree no new error appears,
  and on 14,844 files the parser raises exactly the 19 deprecations
  Zend 8.6 raises.
- Budget checkpoints are unchanged: `BudgetAccountingContractTest`
  passes as before.

### Negative

- Cost: +1.4 % to +1.8 % instructions per steady-state pass over the
  three benchmark corpora, and an estimated +3 % to +4 % in cycles from
  Cachegrind's cache and branch simulation; paired wall-clock rounds on
  a shared 2-vCPU host put it between +2 % and +10 %, still ahead of
  nikic/php-parser (SPEC-004 §5.4). Two hot paths keep their branches
  inline and join the accepted complexity breaches: the walk down a write
  target's chain (`WriteTargets::verdict`) and the parameter loop
  (`PhpParser::parseParameterList`).
- Messages: where Zend reports a syntax error (`++C`, `unset(C)`,
  `$y = &C`, `f(&$x)`) the parser names the problem instead; a
  parameter deprecation omits Zend's function prefix, and an anonymous
  class is `class@anonymous`.
- Left for later, each with a pinned divergence or an inventory entry:
  `static()`, `static[]` and the other expressions PHP does not
  dereference (numbers, unparenthesized closures and `match`, `new A`
  without parentheses, heredocs and backticks); `[&PHP_VERSION->p]` on
  8.6, which Zend substitutes at compile time; the 8.5 deprecation of
  `$http_response_header`, which depends on read context and declared
  parameters; magic-method signature errors (`__debugInfo(): mixed`, a
  static magic method), set-hook parameter defaults and the error for
  `null` defaulting a promoted property; writes through the results of
  the functions PHP compiles to opcodes (`strlen($s)[0] = 1`).

## Alternatives Considered

| Alternative | Reason not selected |
|---|---|
| A visitor after the parse | A walk of every tree; nodes are immutable, so marking writes rebuilds ancestors |
| Reading the token after `=` to recognize `= &` | An extra read per assignment moves the budget's checkpoints |
| Attributes on each 8.6-only target | `withAttribute()` copies the node after its parent was built; the root carries the notes instead |
| Reporting 8.6-only writes in the syntax pass | Syntax diagnostics do not depend on the target, and the cache keeps trees across targets |
| Deprecations behind a `ParseConfig` switch | Zend raises them by default; they are warnings, so `hasErrors()` does not change |
| Walking each constructor body after its class for returns and yields | About 40,000 instructions per constructor of three statements; entering the body costs a property test per return |
| Three pending lists, each tested after every statement | Three tests per statement and a scan per lookup; one map keyed by object id is one test and an `isset()` |

## References

- [RFC: Allow Object Property Writes on Objects Referenced by Constants](https://wiki.php.net/rfc/const_object_property_write),
  [RFC: DocComments for function parameters](https://wiki.php.net/rfc/parameter-doccomments).
- PHP manual: [Migrating from PHP 8.5.x to PHP 8.6.x](https://www.php.net/manual/en/migration86.php),
  [deprecated features in PHP 8.6](https://www.php.net/manual/en/migration86.deprecated.php),
  [in PHP 8.5](https://www.php.net/manual/en/migration85.deprecated.php),
  [in PHP 8.4](https://www.php.net/manual/en/migration84.deprecated.php).
- php-src `Zend/zend_compile.c`, `Zend/zend_language_parser.y`.
- ADR-013, ADR-014, ADR-015; SPEC-004 §5.4.
