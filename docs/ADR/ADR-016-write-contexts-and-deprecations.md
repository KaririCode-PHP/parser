# ADR-016: Write Contexts and Compile-Time Deprecations, by Target Version

## Status

Accepted — [PR #149](https://github.com/KaririCode-PHP/parser/pull/149), merge `ebb80de`. Amended on 2026-12-03 for operands Zend does not compile (below).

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

## Amendment — operands Zend does not compile (2026-12-03)

The conformance corpus (`docs/quality/conformance.md`) found the parser
rejecting what Zend compiles in php-src's `expect_015`: an error in the
right side of `0 && …`. Zend parses that side and does not compile it.
When the left side of `&&`, `||`, `and` or `or` compiles to a constant
that decides the result, `zend_compile_short_circuiting()` never compiles
the right one, so its compile errors and compile-time deprecations are
not raised; its syntax errors and the deprecations of Zend's scanner
(non-canonical casts) are.

1. `ConstantTruth` folds part of what Zend folds there: literals, `true`,
   `false` and `null`, `!`, a sign before a number, and `&&`, `||`,
   `and`, `or` and `xor` over those. Anything else has no truth, and the
   parser checks the right side as usual, so the approximation can report
   an error Zend does not, never hide one Zend reports. Each unary and
   logical node is folded once: folding every left side anew cost n²/2
   folds for a chain of n `&&` (66 s for 10,000 operators in a draft).
2. When the left side decides, `ExpressionParser` parses the right side
   as an operand Zend does not compile: its compile errors
   (`reportCompiled()`), its compile-time deprecations and its write
   checks and PHP 8.6 write notes are held. The appends and `&` elements
   it leaves waiting are dropped when it ends; a stray `&` and a `list()`
   nothing assigns stay, since Zend reports them while it parses. The
   bookkeeping costs the operand's own notes: a draft that compared every
   waiting item cost their product (10.4 s for 10,000 `&` elements and
   10,000 decided operands in one array literal).
3. Under an array literal Zend compiles, `zend_try_ct_eval_array()`
   first evaluates each element as a constant expression, and that pass
   visits both sides of `&&` and `||`: `[0 && $b[]]` is "Cannot use []
   for reading". In an operand that begins inside an array literal, the
   parser keeps the appends.

`expect_015` parses on every target; `deprecation-cases.php` gains seven
decided operands recorded from Zend 8.4.28, 8.5.13 and 8.6.0, and
`ConstantTruthTest` pins the subset.

Left for later: Zend folds more (arithmetic, comparisons, `~`, a sign
before a numeric string and, outside a namespace, the persistent
constants of the running build, as in `PHP_VERSION_ID < 80000 && …`), and
the parser then checks a side Zend skips. In an array literal, Zend's
constant pass also drops the branch a constant `?:` does not take and the
right side of `??` after a constant that is not null, with their compile
errors (`[true ? 1 : $b[]]` compiles); it stops at calls, closures and
assignments, while the parser keeps the appends of a decided operand
anywhere inside the literal (`[f(0 && $b[])]` is rejected, as before this
amendment, though Zend compiles it).

## Amendment — the PHP 8.6 review (2026-12-04)

The differential review of the PHP 8.6 target (`docs/quality/php86-review.md`)
found four more places where the parser or its passes disagreed with
Zend's compiler:

1. A function that returns by reference compiles its returned or yielded
   value for writing. `zend_assert_not_short_circuited()` then rejects a
   nullsafe chain: "Cannot take reference of a nullsafe chain". Zend 8.5
   does it for variables (`zend_is_variable()`), Zend 8.6 for calls too
   (`zend_is_variable_or_call()`). A fetch is an error on every target;
   a method or static call is noted on the tree (`php86Rejects`, beside
   `php86Writes`) and reported for Php86 only. A generator returns by
   value, and Zend marks a function a generator while it parses it, so
   the returns of a function are judged when its body ends.
2. The semantic passes skip what Zend does not compile: the parser marks
   a decided `&&`, `||`, `and` or `or` (`uncompiledRight`), and
   `CompiledChildren::of()` leaves its right side out of the walks of
   `PhpTypeChecker`, `NoDiscardRules`, `PartialSignatureRules` and
   `OverrideConstantRules`.
3. Deprecations: an enum case called `namespace` (8.6); returning by
   reference from a void function (8.1, so Php84); and the type names
   `zend_assert_valid_class_name()` deprecates — `_` since 8.4, and in
   8.6 a name ending in `\_`, and `let` and `is`. A type is checked as
   Zend resolves it, so `Deprecations` follows the class imports of each
   namespace.
4. `#[\DelayedTargetValidation]` beside `#[\Override]` on a constant or an
   enum case: PHP 8.5 checks the target at run time, so Php85 reports
   nothing; PHP 8.6 still checks the parent.

`write-context-cases.php` gains 32 sources and `deprecation-cases.php` 39,
recorded from Zend 8.4.28, 8.5.13 and 8.6.0.

## Amendment — the reads of `$http_response_header` (2026-12-04)

PHP 8.5 deprecates the predefined `$http_response_header` (RFC
deprecations_php_8_5). Zend raises the deprecation at compile time, for
a read of the variable that comes, in the order it compiles a body,
before any write in that body (`zend_try_compile_cv()`, flag
`has_assigned_to_http_response_header`, reset for each function,
method, closure, arrow function and hook). The parser left it out
because it depends on how Zend fetches each occurrence; the conformance
corpus missed it twelve times on 8.5 and 8.6.

`ResponseHeaderReads` walks the tree after the parse, only when the
source names the variable, and notes each such read for Php85 and
later. It follows Zend's order and fetch kinds:

- the target of an assignment before its value, a list after it, and
  `??=` as `isset()`, then the value, then the write; `while` and `for`
  conditions after the body; every `switch` case and `match` condition
  before the bodies; an array key before its value;
- writes: assignment targets and the containers below them, `&`
  operands, list items, `foreach` keys and by-reference subjects, values
  returned or yielded by reference, and a parameter of that name;
- neither: `isset()`, `empty()`, `??`, `unset()`, compound assignments,
  `++` and `--`, closure uses, `static` and `catch` variables;
- reads: the rest, `global` and a `foreach` value included;
- arguments: a write when the callee Zend knows at compile time takes the
  parameter by reference, a read when it takes it by value; for an
  unknown callee a variable is read and a dimension or a property is
  left to the call. Zend knows internal functions and the top-level
  functions declared earlier, named fully qualified or outside a
  namespace; `$this->m()` for a private or final method declared earlier
  where the scope is known; `self::m()` and the class's own name; the
  public methods of a class bound early (no interface, no trait, its
  parent bound). `BuiltinReferenceParameters`, generated from the php-src
  stubs by `tools/quality/reference-parameters.php`, lists the 133
  internal functions with a by-reference parameter;
- `${'http_response_header'}` and literal concatenations fold into the
  name; `${__FUNCTION__}` and the other magic names go through
  `zend_compile_simple_var_no_cv()`, which deprecates every read and
  counts no write.

`deprecation-cases.php` gains 238 sources recorded from Zend 8.4.28,
8.5.13 and 8.6.0, and `ResponseHeaderReadsTest` seven partial
applications recorded from Zend 8.6.0; on the 27 corpus sources that name
the variable the parser raises what Zend raises on 8.5 and 8.6.
`KaririCodeCacheBridge` moves external entries to `ast-v6`, since a tree
cached before lacks these notes. Left out: a name split
across literals (`${'http_' . 'response_header'}`), in a source that
never names the variable whole; Zend 8.6 also knows the constructor of a
class bound early, so a by-reference constructor argument is a write on
8.6 and a read on 8.5, and the parser follows 8.5; a function Zend
resolves through `use function`; and Zend resolves only the functions of
the extensions it loaded, where the parser assumes all of php-src's.

## Amendment — what Zend's constant evaluation drops (2026-12-11)

Zend evaluates a constant expression before it compiles it
(`zend_const_expr_to_zval()`: `zend_eval_const_expr()`, then
`zend_compile_const_expr()`). The evaluation folds a `?:` whose condition
is a constant into the branch it takes, a `??` whose left side is a
constant into that side, or into its right side after null, and a `&&` or
`||` that a constant decides; what it drops is neither evaluated nor
compiled. `const X = true ? 1 : $x;` compiles. The parser's constant
expression checks looked at every branch, and #241 added `new` and
`match` to what they reject there.

1. `ConstantFolding` keeps of `?:` and `??` what Zend keeps when
   `ConstantTruth` knows the condition or the left side, which now also
   knows `__LINE__` and an empty array, both constants for Zend. Where it
   does not, both sides are kept, as Zend keeps them when it cannot fold:
   the approximation of the first amendment, which may report what Zend
   folds away (a persistent constant, arithmetic), never hides what it
   reports.
2. `ConstantExpressionRules` checks an initializer in Zend's two steps.
   The evaluation reports a class constant fetched through `\self`,
   `\parent` or `\static` ("'\self' is an invalid class name"), the first
   one it meets in its order: an array's values before its keys, the
   operands of an operator it folds, both sides of `&&`, the class and the
   arguments of `new`, nothing below a call, a closure or `match`; it
   follows only the branches it knows Zend keeps. Then the compilation
   checks what is left, without the side of `&&` or `||` a constant decides
   (`uncompiledRight`).
3. `PhpTypeChecker` walks an initializer without the side Zend drops, and
   leaves its class names to `ConstantExpressionRules`. In other code Zend
   evaluates the same way an array literal's elements, a static variable's
   initializer and the conditions of `switch` and `match`, and compiles
   both sides elsewhere: the walk does not report a class name in a side a
   constant decides there, whatever the context.

Left for later: the other checks of a dropped side in runtime code (`[true
? 1 : $b[]]`, the first amendment); the 8.4 version gates of closures,
first-class callables and casts in constant expressions, which a dropped
branch still raises; a ternary or a coalesce as the condition of another
(`(true ? false : $y) ? $x : 1`) and an escaped string, which the parser
does not fold; and the arguments of a partial application in a PHP 8.6
constant expression, which Zend evaluates.

## References

- [RFC: Allow Object Property Writes on Objects Referenced by Constants](https://wiki.php.net/rfc/const_object_property_write),
  [RFC: DocComments for function parameters](https://wiki.php.net/rfc/parameter-doccomments),
  [RFC: Deprecations for PHP 8.5](https://wiki.php.net/rfc/deprecations_php_8_5).
- PHP manual: [Migrating from PHP 8.5.x to PHP 8.6.x](https://www.php.net/manual/en/migration86.php),
  [deprecated features in PHP 8.6](https://www.php.net/manual/en/migration86.deprecated.php),
  [in PHP 8.5](https://www.php.net/manual/en/migration85.deprecated.php),
  [in PHP 8.4](https://www.php.net/manual/en/migration84.deprecated.php).
- php-src `Zend/zend_compile.c` (`zend_compile_return()`, `zend_compile_yield()`,
  `zend_assert_valid_class_name()`, `zend_try_compile_cv()`,
  `zend_compile_args()`), `Zend/zend_language_parser.y`.
- ADR-013, ADR-014, ADR-015; SPEC-004 §5.4.
