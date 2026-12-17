# How the parser works

What happens between a source string and a `ParseResult`: the passes and what
each one adds, the two techniques that build the tree, why the tree is
immutable and its positions are computed late, and how problems in the source
become diagnostics instead of exceptions. Each section names the decision
record that holds the reasons and the measurements.

## The passes

```text
            ┌───────┐  tokens  ┌───────┐  tree  ┌──────┐ symbols ┌───────────┐
source ───► │  Lex  │ ───────► │ Parse │ ─────► │ Bind │ ──────► │ TypeCheck │ ───► ParseResult
            └───────┘          └───────┘        └──────┘         └───────────┘      tree, diagnostics,
                                                 optional          optional          timings per pass
```

- **Lex** turns the bytes of the source into tokens. `PhpLexer` produces
  them one at a time, as the parser asks, and the parser keeps a window of
  them rather than every token of the file
  ([ADR-013](../ADR/ADR-013-streaming-and-resource-budgets.md)). When
  ext-tokenizer is loaded and a source is small enough, `NativeTokenStream`
  instead reads PHP's own tokenizer into columns of kinds, texts and offsets,
  without an object per token
  ([ADR-014](../ADR/ADR-014-indexed-native-path.md)); the test suite checks
  that both paths give the same tree.
- **Parse** builds the tree from the tokens, reading them through a
  `TokenCursor` that can mark a position and return to it, for the constructs
  the parser recognizes only a few tokens further on. Parse also reports what
  the target version does not accept: syntax a later PHP added (9631), writes
  to what cannot be written (9624) and compile-time deprecations (9630)
  ([ADR-016](../ADR/ADR-016-write-contexts-and-deprecations.md)).
- **Bind**, when the parser has a `NameBinder`, records the classes,
  functions and imports the file declares in a symbol table, scope by scope.
  It reports no undefined names: that would need the project's class map.
- **TypeCheck**, when it has a `PhpTypeChecker`, makes the compile-time checks
  of PHP's compiler that need those symbols: property hooks, constant
  expressions, `#[\NoDiscard]` and the linking of classes
  ([ADR-018](../ADR/ADR-018-compile-time-class-linking.md)).

With `optimize: true`, a lookup before Lex can return the tree of the same
source parsed earlier, and skip Lex and Parse
([ADR-009](../ADR/ADR-009-optimize-pass-ast-memoization.md)). Each pass's
time is in `ParseResult::$passTimings`, so a slow file shows which pass is
slow.

## Two techniques for two kinds of syntax

Statements and declarations are parsed by **recursive descent**: one method
per construct, chosen by the keyword the statement starts with (`if`,
`class`, `function`, `return`). Their shapes are irregular, and a keyword
says at once which one comes.

Expressions are parsed by **Pratt's top-down operator precedence**
([ADR-001](../ADR/ADR-001-pratt-tdop-expression-engine.md)). PHP has 17
levels of operator precedence with left, right and no associativity, and
operators that are prefixes, infixes and postfixes. A grammar written as
rules would need a function per level, and a call per level for each operand.
A Pratt parser gives each token two numbers, how strongly it binds to its left
and to its right, and one loop compares them, so an operand costs one
dispatch whatever its depth in the precedence table. Adding an operator is an
entry in the table and a case in the loop.

Both are written by hand, not generated from a grammar. That is what lets the
parser decide what to do at each error (the next section) and what lets the
hot paths be tuned against measurements (the decision records from
[ADR-005](../ADR/ADR-005-lexer-hotpath-optimisations.md) on).

## Errors are values

A source with errors is the normal case for an editor, so `parse()` does not
throw on it. Each problem becomes a `Diagnostic` in the result's
`DiagnosticBag`: a stable code, a severity, the pass that found it, a message
and a span. The codes are grouped by pass in ranges of block 9500–9999
([SPEC-001](../SPEC/SPEC-001-error-code-ranges.md)): 95xx for the lexer, 96xx
for the syntax, 97xx for the binder, 98xx for the type checker.

Where the syntax is wrong, recovery repairs it or skips to a point where
parsing can resume, and leaves an `ErrorNode` in the tree where it gave up,
so the rest of the file still has its tree.
[Why a broken file still has a tree](error-recovery.md) explains how.

Exceptions are kept for mistakes in the use of the API: a configuration that
cannot work, or a strict printer given a tree it cannot print, throws
`ConfigurationException` with a `PsCode`; calling `parse()` on a parser that
is already parsing throws `LogicException`
([ADR-011](../ADR/ADR-011-codes-and-exceptions.md)).

## An immutable tree

Every node is an object of a final class of `KaririCode\Parser\Core\AST` with a
`NodeKind`, its children in source order and a span. Nodes do not change once
built. `withAttribute()` returns a copy with one more annotation, and
`NodeTraverser` rebuilds the parents of a node a visitor replaces, so the tree
it was given stays as it was.

That costs a copy where a mutable tree would change a field, and it buys what
the parser's users need:

- A tree can be cached and shared: the `optimize` cache and
  `KaririCodeCacheBridge` hand the same tree to several results and
  processes.
- Two tools can read one tree at once, in two Fibers, without locks.
- A rewrite cannot damage the tree it started from, so a tool can compare
  before and after.

The parser also attaches comments to the nodes they precede, statements,
members, parameters, hooks and cases
([ADR-015](../ADR/ADR-015-comments-in-the-ast.md)), so a tool can read doc
comments from the tree and the printer can write them back.

## Positions computed when they are read

A span always holds two byte offsets, of its first byte and of the byte after
its last one. Lines and columns are built the first time a span's `start` or
`end` is read, from a table of line starts built on the first such read
([ADR-020](../ADR/ADR-020-lazy-span-positions.md)). Most spans of a tree are
never read: a linter reads the spans of what it reports, an editor those of
the visible lines. Computing every position during the parse was measured at
about a fifth of its time, so the parse no longer pays it.

Offsets count bytes, lines count from 1 and columns count bytes from 0, which
is what a byte-oriented tool needs. `LspDiagnosticBridge` converts positions
to the characters of UTF-8, UTF-16 or UTF-32 that an editor counts, and
`DefaultDiagnosticFormatter` shows columns from 1.

## Measured, then locked

The parser is meant to sit in the loop of an editor and of CI on large
codebases, so its speed is a requirement, and every optimisation is a decision
record with the measurement that justified it, including the ones that were
tried and rejected
([SPEC-004](../SPEC/SPEC-004-performance-optimisation-catalogue.md)). Once
made, a gain is held by performance locks: on fixed corpora, CI counts with
Cachegrind the instructions this parser and nikic/php-parser execute, and fails
a change that raises their ratio by more than 1 % over the recorded one
([ADR-021](../ADR/ADR-021-performance-locks.md)). The
[README](../../README.md#performance) gives the latest comparison with other
PHP parsers and the conditions it was measured under.

## Further reading

- [The documentation index](../README.md) lists every decision record and
  specification.
- [Tutorial: build a checker](../tutorials/first-checker.md) uses the parts
  described here.
- [What a version number promises](stability.md): which of these parts a
  release may change.
