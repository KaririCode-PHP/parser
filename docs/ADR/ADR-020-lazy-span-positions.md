# ADR-020: Lazy Span Positions

## Status

Accepted — PR #173.

## Date

2026-12-04

## Context

`tools/quality/parser-benchmark.php` times a parse-only pass over a corpus
(every file under 60 KB, tests and fixtures left out), one engine per
process, and keeps the minimum of its samples. Run in interleaved rounds
pinned to one core, against nikic/php-parser 5.10.0,
microsoft/tolerant-php-parser 0.1.2 and phpactor/tolerant-php-parser
(`dev-main` at `e2b5a43`), main at `e66b353` was slower than the fastest
of the others in all nine lanes (three corpora, PHP 8.4, 8.5 and 8.6),
1.065 to 1.187 times its time, and the fastest was always
nikic/php-parser; in four lanes it was the slowest of the four.

An Excimer profile of the nikic corpus (268 files, 61,458 tokens per pass)
on PHP 8.4 put 23.6 % of a parse in spans. A pass built 35,639 `Span` and
52,739 `Position` objects, each position with its line (a column of the
native projection) and its column (from the last newline before it). The
benchmark reads none of them. Inside the package, the readers that run on
every parse need offsets only: compile-time linking orders classes and
locates errors by offset, the NoDiscard and constant-expression rules key
diagnostics by offsets, heap regions are named by an offset, the printer
places comments by offset. Lines and columns are read for the diagnostics
a consumer formats, a few per file, and by the LSP bridge for the same
diagnostics.

`Span` was a `final readonly` value object holding two positions. ARFA
makes value objects final and readonly (`ArfaConformanceTest`); a
readonly class cannot declare property hooks (errata E040), and ARFA
forbids `__get`.

### Prior Art

- microsoft/tolerant-php-parser keeps offsets on tokens (`fullStart`,
  `start`, `length`) and computes a line and character on request
  (`PositionUtilities`, `FilePositionMap`). `FilePositionMap` starts each
  request from the offset of the previous one; its docblock records that
  precomputing every offset was slower, since some were never needed, and
  that caching earlier answers was unnecessary, since requests come close
  together.
- nikic/php-parser 5 gives each node six attributes copied from its first
  and last tokens (`startLine`, `startFilePos`, `startTokenPos` and their
  `end` counterparts); it stores no column.

## Decision

1. A span built by a parse holds its two byte offsets, `startOffset` and
   `endOffset` (new public properties, written only by the class), and the
   `SourceLines` of its source. `start` and `end` are `get` hooks that
   build the position on the first read and keep it. A span built from
   positions (`new Span($start, $end)`, `Span::zero()`, unserialization)
   holds them, as before.
2. `SourceLines` (`KaririCode\Parser\Core\Token`, internal) builds the table of
   line starts on its first request, so a parse whose positions nobody
   reads never scans for lines. Each request starts from the line the
   previous one found: that line or the next costs a comparison or two,
   any other a binary search. It caches no position: measured, a cache by
   offset made reading every node's positions no faster (30 to 38 ms
   against 31 to 33 ms on the nikic corpus) and held 1.3 MB more.
3. The columnar `TokenCursor` builds one blank span per source and copies
   it (`clone`, two offsets) for each token span and each joined range.
   `Span::merge()` of two spans of one parse compares offsets and returns
   an operand that covers the other as it is; spans of different kinds
   merge by their positions, as before. The native projection no longer
   carries a line column; comments keep the engine's line.
4. `Span` is `final` but not `readonly`, the one exception to ARFA's
   final readonly value objects. `ArfaConformanceTest` checks that it is
   final and that every public property is `private(set)`.
5. `equals()` compares offsets, lines and columns and holds across the two
   kinds of span. `==` compares properties: a parsed span is not `==` to a
   span built from the same positions. `__serialize()` writes the two
   positions, as the readonly class did, so cached trees and their format
   (`ast-v6`) do not change; `__debugInfo()` prints the two positions.
6. The package reads `startOffset` and `endOffset` wherever it needs an
   offset (compile-time linking, the NoDiscard and constant-expression
   rules, heap regions, the printer, string interpolation).

## Measurements

Parse only, minimum of 3 interleaved rounds of 5 samples, one core,
milliseconds (ratio: KaririCode over the fastest of the other three):

| PHP | Corpus | `e66b353` | ratio | This change | ratio | nikic 5.10.0 |
|---|---|---|---|---|---|---|
| 8.4.28 | nikic | 91.1 | 1.132 | 69.9 | 0.959 | 72.9 |
| 8.4.28 | own | 255.5 | 1.142 | 178.1 | 0.896 | 198.7 |
| 8.4.28 | symfony | 326.3 | 1.080 | 229.0 | 0.884 | 258.9 |
| 8.5.13 | nikic | 88.6 | 1.179 | 68.6 | 0.888 | 77.3 |
| 8.5.13 | own | 247.4 | 1.114 | 178.8 | 0.941 | 190.1 |
| 8.5.13 | symfony | 328.7 | 1.094 | 252.9 | 0.948 | 266.6 |
| 8.6.0 | nikic | 86.1 | 1.187 | 67.8 | 0.920 | 73.7 |
| 8.6.0 | own | 234.1 | 1.068 | 187.7 | 0.914 | 205.2 |
| 8.6.0 | symfony | 314.2 | 1.065 | 239.3 | 0.868 | 275.8 |

The two columns come from different runs on one machine: compare the
ratios, not the times across runs. The own corpus is the package's `src` at each
revision (308 and 309 files).

Memory, the trees of the nikic corpus kept alive: 14.9 MB at `e66b353`,
13.6 MB with this change, 19.4 MB once every node's `start` and `end`
have been read (positions are no longer shared between spans).

Reading every position costs more than before. Parsing the nikic corpus
and then reading `start` and `end` of every node took 89 to 103 ms at
`e66b353` (parse 83 to 95, reads 6 to 9) and 100 to 105 ms with this
change (parse 68 to 72, reads 31 to 33): about 0.4 µs per position on its
first read, a hook call and a `Position` object. A consumer that reads
most positions of most trees gains nothing; one that reads a few gains
almost all of the parse.

## Consequences

### Positive

- The parser is the fastest complete pure-PHP parser in the nine lanes
  measured, and the trees it keeps are 9 % smaller.
- Offsets are available without building positions.

### Negative

- `==` and PHPUnit's `assertEquals()` tell a parsed span from one built
  from the same positions; tests compare spans with `equals()` or by their
  numbers, and trees from the indexed and the streaming paths, which share
  objects differently, with `tests/CanonicalTree.php`.
- Two spans that start at the same byte hold two equal `Position` objects:
  `===` between them is false where it used to be true.
- Every read of `start` or `end` calls a hook, about 30 ns once built
  against 10 ns for a readonly property; reading every position of a tree
  costs more than before (see Measurements).
- `(array)` on a parsed span lists its offsets and source lines, not its
  positions.
- One documented exception to ARFA's readonly value objects.

## Alternatives Considered

| Alternative | Reason not selected |
|---|---|
| Six integers per span, positions built from them on read | Measured 2 ms per pass on the nikic corpus: lines and columns are still computed for every span |
| Native lazy ghosts (`ReflectionClass::newLazyGhost()`) | An `(array)` cast does not initialize a ghost, which the canonical tree walks rely on, and each ghost carries its initializer's state |
| `__get` | Forbidden by ARFA; a magic call per read |
| Offsets on the nodes, spans built by `span()` | Changes the constructor of every AST node, which ADR-019 makes stable |
| A position cache by offset in `SourceLines` | No faster when every position is read, 1.3 MB more (Decision 2) |

## References

- ADR-005 (lexer hot path), ADR-014 (indexed native path), ADR-019
  (compatibility); SPEC-004 §5.11.
- microsoft/tolerant-php-parser 0.1.2: `src/Token.php`,
  `src/PositionUtilities.php`, `src/FilePositionMap.php`.
- nikic/php-parser 5.10.0: `lib/PhpParser/ParserAbstract.php`,
  `getAttributes()`.
- PHP RFCs: [Property hooks](https://wiki.php.net/rfc/property-hooks),
  [Asymmetric visibility v2](https://wiki.php.net/rfc/asymmetric-visibility-v2).
