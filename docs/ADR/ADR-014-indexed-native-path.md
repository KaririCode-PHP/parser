# ADR-014: Indexed Native Path — PhpToken Projection, Columnar Cursor and Lazy Spans

## Status

Accepted — [PR #145](https://github.com/KaririCode-PHP/parser/pull/145), merge `533db7e`. Amended on 2026-12-03 for numbers and `__halt_compiler()` (below).

## Date

2026-12-02

## Context

The bounded indexed cursor of PR #141 lexes sources of up to 64 KiB and
16,384 tokens with `PhpLexer` and keeps every token as a `Token` object
with its `Span` and two `Position` objects. On the three benchmark corpora
(the package's own sources, nikic/php-parser and Symfony components),
main `b048412` took about 2.4 times as long as nikic/php-parser 5.10.

Profiles with Valgrind Cachegrind and phpdbg opline counts pointed at
three costs: one allocation group per token, linear enum comparisons in
the Pratt dispatch (an enum `match` compiles to a chain of class-constant
fetches and identity tests) and opline dispatch in general, so the code
footprint per token mattered more than any single branch.

The change had to keep three things exact: the serialized AST and the
ordered diagnostics, the sequence of reads on a budgeted streaming
cursor (each read counts toward the budget's checkpoints, ADR-013), and
the quality gates of Spec V4.3.3.

### Prior Art

- ADR-005 (lexer hot path), ADR-006 (Pratt engine), ADR-013 (streaming
  cursor and budgets) and PR #141 (bounded indexed cursor).
- PHP's tokenizer extension: `PhpToken::tokenize()` runs the engine's own
  scanner in C.
- Structure-of-arrays layouts; the Zend engine compiles a `match` over
  string literals to a jump table (`ZEND_MATCH`) and a `switch` over
  integers to `ZEND_SWITCH_LONG`.

## Decision

1. `NativeTokenStream` projects `PhpToken::tokenize()` into four columns
   (kinds, lexemes, offsets, lines) plus the source, with no `Token`
   objects. It declines the source — and the parser falls back to the
   existing paths — wherever `PhpLexer` could scan it differently: a bare
   carriage return, an octal escape above `\377`, an unterminated
   comment, `#[` after `->`, `__halt_compiler()`, or any token whose
   re-scan does not end where the engine's token ends.
2. `TokenCursor::fromColumns()` reads kinds and lexemes straight from the
   columns. Spans travel as handles (a token index or a `Span`);
   `join()` reproduces `Span::merge()`, ties included. `Position` and
   `Span` objects are built on demand, at most once per token index, and
   shared per index, never per offset.
3. The parser reads the current kind from the column and keeps a cursor
   method as the fallback (`$cursor->kinds[$cursor->position] ??
   $cursor->tokenKind()`), so a streaming cursor makes exactly the reads
   it made before. `tokenKind()` answers only where the column cannot: a
   streamed cursor, or a columnar one past its end (Eof). Swapping the two
   operands therefore breaks every indexed parse, which keeps the idiom
   visible to mutation testing. Dispatch keys on the kind's name, which
   the engine turns into jump tables, and the Pratt loop builds leaf
   operands without a call per operand.
4. The path applies only to unbudgeted parses within PR #141's bounds.
   Budgeted parses and larger sources keep the streaming `PhpLexer` path.
5. Equivalence is part of the test suite: `NativeTokenStreamTest`
   compares the projection with `PhpLexer` and the indexed parse with the
   streaming one, and `BudgetAccountingContractTest` pins the checkpoint
   counts and recursion depth of budgeted parses to the values the parser
   had before this path. The complexity baseline lists the three hot loops this
   design keeps inline: `ExpressionParser::parse`, `TokenCursor::join`
   and `NativeTokenStream::project`.

## Consequences

### Positive

- About 2.4 times as fast as main on the three corpora, and 2–8 % faster
  than nikic/php-parser 5.10 by minimum time on PHP 8.4, PHP 8.5 and
  PHP 8.4 with OPcache (SPEC-004 §5.2).
- Identical serialized ASTs and diagnostics, identical budget checkpoints
  on the streaming path, no new runtime dependency.

### Negative

- Two scanners must agree. `NativeTokenStream` encodes decisions of
  `PhpLexer`; a change to either needs the differential tests and, where
  they diverge, a decline.
- The engine's tokenization changes between PHP versions (`T_PIPE`,
  `T_VOID_CAST`) and must be tracked.
- `TokenCursor` grows to 42 public methods (soft budget 10) and the
  complexity baseline gains three entries.
- Sources above 64 KiB or 16,384 tokens and budgeted parses gain nothing;
  the benchmark corpus excludes files of 60 KB or more.
- Named arguments on the hottest constructors cost about 2 % of the
  instructions. Exempting them would need an erratum to the named-argument
  rule of Spec V4.3.3, not a code change.

## Alternatives Considered

| Alternative | Reason not selected |
|---|---|
| Keep `Token` objects and tune `PhpLexer` further | One allocation group per token remains however fast the scan gets |
| Native lexer through FFI or a C extension | Adds a runtime dependency and an ABI surface |
| Share `Position` objects by offset | Changes the serialized AST |
| Positions materialised lazily inside `Span` | Changes public value objects; a larger redesign |
| Positional arguments for `Position` | Conflicts with the named-argument rule of Spec V4.3.3 |

## Amendment — numbers and `__halt_compiler()` (2026-12-03)

The conformance corpus (`docs/quality/conformance.md`) found both scanners
reading numbers and `__halt_compiler()` differently from Zend's, so both
now follow it, and the projection takes what it used to decline:

- Numbers end where Zend's scanner ends them: `_` only between two
  digits, a radix prefix (`0x`, `0o`, `0b`) only before a digit of its
  radix, an exponent only before a digit. `1__0`, `1_`, `0x_1` and `1e`
  end before what Zend does not take. The projection takes the engine's
  number token as it is, an integer for a radix prefix, a float for a
  dot or an exponent; it no longer re-scans it.
- After `__halt_compiler`, both scanners stop three significant tokens on
  (the parentheses and the `;` or `?>`) and return the rest of the source
  as one InlineHtml token, as `token_get_all()` does. The projection
  declines only `__halt_compiler` after `::`: the engine stops scanning
  there too, but PHP's compiler does not halt for a static call, and
  `PhpLexer` follows the compiler. After `->` and `?->` the engine reads
  a name and does not stop either.

The lexer differential over 19,116 package files and 27,133 php-src test
files finds no token that differs; the projection declines 3 and 56 of
them.

## References

- PR #141 (bounded indexed cursor) and the pull request of this change.
- ADR-005, ADR-006, ADR-013; SPEC-004 §5.2 and §6.
- PHP manual: [PhpToken::tokenize](https://www.php.net/manual/en/phptoken.tokenize.php).
- PHP RFC: [match expression v2](https://wiki.php.net/rfc/match_expression_v2).
