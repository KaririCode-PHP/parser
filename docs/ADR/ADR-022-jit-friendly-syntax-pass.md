# ADR-022: JIT-Friendly Syntax Pass

## Status

Accepted — PR #181.

## Date

2026-12-05

## Context

Without the JIT this parser leads the competition in all 18 lanes; under
PHP's tracing JIT (`opcache.jit=tracing`, the lane CI times) it took
1.089 to 1.233 times the time of nikic/php-parser in the runs that
followed ADR-021, worst on PHP 8.4. On the corpus of nikic/php-parser
both parsers execute about 400 M instructions per steady pass under the
JIT (Valgrind Callgrind), yet this parser took about 25 % more time. The
difference is where the instructions run: 35 % of nikic/php-parser's run
in code the JIT compiled, 20 % of this parser's. The rest went to the
interpreter and to the engine's helpers, where code runs slower:

- **Named arguments.** The tracing JIT compiles no argument passed by
  name ("Named parameters not supported in JIT", `zend_jit_trace.c`): each
  one calls the interpreter's send handler and `zend_handle_named_arg()`,
  about 20 M instructions per pass. Spec V4.3.3 §30 names every argument
  of a call with three or more, and the parser's hottest calls are such
  calls: the infix rules of the Pratt loop and the AST node constructors.
- **`finally` blocks.** The JIT does not trace `ZEND_FAST_CALL` and
  `ZEND_FAST_RET`. The Pratt frame (`ExpressionParser::parse()`), the
  statement frame and the type frame restored their depth in a `finally`
  block, so a trace through any of them aborted, and after sixteen aborts
  the JIT blacklists the function that started it: the parser's central
  frames ran in the interpreter.
- **`??`, `?->` and `max()`.** The trace compiler calls the interpreter's
  handlers for `ZEND_COALESCE` and `ZEND_JMP_NULL`, and `max()` is an
  internal call with a frame: in the lexer's loop once per token, in the
  cursor's cascade check once per consumed token, and in the Pratt frame
  several times per expression.
- **The exit budget.** The parser's traces use all 8192 side exits the
  JIT allows (`opcache.jit_max_exit_counters`); later traces are refused.
  Raising the limit made the parser no faster, so this record does not
  pursue it, and the setting is the user's, not the library's.

Class-typed parameters and properties cost another 8 % of the
instructions under the JIT (`zend_check_user_type_slow()`,
`zend_verify_property_type()`); removing native types from private
methods was offered and not adopted.

## Decision

1. **Erratum to Spec V4.3.3 §30, approved by the maintainer on
   2026-12-05.** In the syntax pass (`src/Core/Lexer`, `src/Core/Token`,
   `src/Core/Parser`), a call to a private method of the enclosing class, on
   `$this`, `self` or `static`, and a call to the constructor of an AST
   node (`KaririCode\Parser\AST\…`) may pass its arguments by position.
   Every other call with three or more arguments still names them.
   `ArfaConformanceTest::callSitesWithThreeOrMoreArgumentsNameThem`
   accepts exactly this scope.
2. **No `finally` block on a hot frame.** The Pratt frame and the array
   item loop restore their state on each way out, and in a `catch` that
   rethrows, so a reused `ExpressionParser` starts clean after an abort
   (`ExpressionAbortIsolationTest`). The statement and type frames
   restore nothing on a throw: `PhpParser::parseSyntax()` resets the
   depth an aborted parse leaves (`ResourceLimitsTest::
   testStatementDepthOfAnAbortedParseDoesNotCarryOver`).
3. **Constructs the trace compiler compiles.** The lexer's projection
   reads a packed table of kinds with `isset()` instead of `??`, reads the
   token after `(` without `?->`, and leaves the loop over the native
   tokens a piece spans to `skip()`, since an inner loop ends the trace
   of an outer one. The cursor tests its diagnostic bag for null before
   the cascade check. The Pratt frame tests the budget for null and
   compares counts instead of calling `max()`.
4. **Less work per type.** `Deprecations::noteTypeName()` resolves a
   type name only when it is qualified, when an import may resolve it to
   a deprecated name, or when it is one of `_`, `is` and `let`.

## Consequences

### Positive

- Under the JIT on PHP 8.4, a steady pass runs 5.4 % fewer instructions
  on the nikic and Symfony corpora; on the nikic corpus, 10 M fewer of
  them in named-argument handling and 11 M fewer in the interpreter
  (SPEC-004 §5.13).
- Wall-clock time under the JIT, fastest of eight interleaved rounds on
  the development sandbox: 0.92 to 0.98 of main's on PHP 8.5 and 8.6 and
  on PHP 8.4's own and nikic corpora; on PHP 8.4's Symfony corpus three
  runs gave 0.92 to 1.08, where one tree's fastest sample varied by up
  to 36 % between processes.
- Without the JIT, 2.0 to 2.8 % fewer instructions on the three corpora
  of the instruction gate; the baseline records the new ratios.

### Negative

- Positional arguments say less at the call site. The erratum keeps them
  inside the syntax pass, to private methods and node constructors whose
  parameters PHPStan and Psalm check at level max.
- The Pratt frame repeats its restore on each way out, and its cognitive
  complexity passes the §13 limit: `phpstan.neon` accepts it, as it
  accepts the lexer's loop and the cursor's span join.
- The parser still does not lead the JIT lanes. The class type checks,
  the objects of the tree and the engine's tokenizer remain; this record
  closes about a quarter of the gap.

## Alternatives Considered

| Alternative | Reason not selected |
|---|---|
| Keep §30 everywhere | The JIT compiles no named argument; the hottest calls of the syntax pass are calls with three or more |
| Exempt whole files from §30 | Calls to public methods and to other classes keep their names at no cost to speed |
| Phpdoc types on private methods | Offered, not adopted: native types stay |
| Raise `opcache.jit_max_exit_counters` | A deployment setting, not the library's; a limit eight times larger measured no faster |
| Keep the cursor in a property instead of a parameter | About 2 % from fewer type checks for a change to nearly every method of the parser; deferred |
| `function` JIT mode | Not the lane CI times |

## References

- ADR-005 (lexer hot path), ADR-006 (Pratt loop), ADR-014 (indexed native
  path), ADR-021 (performance locks); SPEC-004 §5.13.
- PHP source, [`ext/opcache/jit/zend_jit_trace.c`](https://github.com/php/php-src/blob/PHP-8.4/ext/opcache/jit/zend_jit_trace.c)
  (PHP-8.4): the opcodes the trace compiler compiles, and "Named
  parameters not supported in JIT".
- PHP Manual, [OPcache runtime configuration](https://www.php.net/manual/en/opcache.configuration.php):
  `opcache.jit=tracing` is `CRTO = 1254`; the defaults of
  `opcache.jit_max_exit_counters` (8192), `opcache.jit_max_root_traces`
  (1024) and `opcache.jit_blacklist_root_trace` (16, the attempts before a
  root trace is blacklisted).
- KaririCode Specification V4.3.3 §13, §30.
