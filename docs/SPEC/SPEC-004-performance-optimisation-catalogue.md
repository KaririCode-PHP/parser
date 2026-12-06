# SPEC-004: Parser V4.0 Performance Optimisation Catalogue

**Version:** 4.0 (amended for 4.1.0 by ADR-012)  
**Status:** Active  
**ARFA revision:** 1.3  
**Date:** 2026-03-07

---

## 1. Purpose

This document is the canonical reference for all performance optimisations
applied to `KaririCode\Parser` V4.0. It records:

- The original anti-pattern and its asymptotic cost
- The replacement implementation and its complexity
- The literature basis for the decision
- Outstanding items deferred to v4.1

Every gap listed here corresponds to a code change and (where architectural)
an ADR. This SPEC is the single source of truth for performance regression
prevention: any future change that reintroduces a listed anti-pattern must
first update this document with a rationale.

---

## 2. Notation

| Symbol | Meaning |
|--------|---------|
| n | Total tokens in source file |
| k | Tokens in current incremental change region |
| h | Characters in an inline-HTML or block-comment span |
| s | String literals in source file |
| d | Diagnostics emitted per parse run |
| P | Number of pipeline passes (5 in ARFA 1.3) |

Complexities are per-call unless noted otherwise.

---

## 3. Gap inventory

### 3.1 P0 — Critical (fixed in V4.0)

#### GAP-1 · `$flush` closure per interpolated string
**File:** `src/Lexer/PhpLexer.php` — `scanInterpolatedStringFull()`  
**Before:** `$flush = function(...) use (...) {}` allocated per string → O(s) closures per file  
**After:** `flushEncapsedSegment()` private named method, zero allocation  
**Δ allocations:** −s × ~320 B per parse run (s = string count)  
**ADR:** ADR-005 §3  
**Ref:** Stogov "PHP 8.0 JIT" (2019)

#### GAP-2 · `array_shift()` in `TokenBuffer`
**Withdrawn (ADR-012):** nothing used `TokenBuffer`, and 4.1.0 removes it.  
**File:** `src/Token/TokenBuffer.php` (removed)  
**Before:** `array_shift()` on overflow → O(n) `memmove` of entire buffer zval[]  
**After:** Circular ring buffer with `$head`/`$tail`/`$count` → O(1) push/get/clear  
**Δ time:** ~144 B memmove eliminated per overflow (capacity=10)  
**ADR:** ADR-008 §2  
**Ref:** CLRS *Introduction to Algorithms* §10.1

#### GAP-5 · `substr()` per-char in `scanInlineHtml()`
**File:** `src/Lexer/PhpLexer.php` — `scanInlineHtml()`  
**Before:** `while ... substr($source, $offset, 2) !== '<?'` → O(h) allocations + O(h) comparisons  
**After:** `strpos($source, '<?', $offset)` → 1 C/SIMD call; tracking loop bounded to h  
**Δ time:** ~600× faster for 10 KB HTML blocks; O(h) → O(1) + O(h) for line tracking  
**ADR:** ADR-005 §2  
**Ref:** Aho et al. "Dragon Book" §3.8; glibc `memmem()` SSE4.2/AVX2

#### GAP-7 · O(n) LRU eviction in `AstCache`
**File:** `src/Optimization/AstCache.php`  
**Before:** `foreach` over all entries comparing `accessTime` → O(capacity) per eviction  
**After:** PHP insertion-ordered array as LRU queue; `array_key_first()` eviction → O(1)  
**Δ time:** O(32) → O(1) per cache eviction; negligible in absolute terms but correct  
**Ref:** Knuth TAOCP Vol. 1 §2.2.5; Sleator & Tarjan CACM 1985

#### GAP-8 · `crc32()` as cache key
**File:** `src/Optimization/AstCache.php`  
**Before:** `crc32($source)` — 32-bit output, birthday collision at ~65 536 inputs  
**After:** `hash('xxh3', $source)` — 64-bit, non-cryptographic, faster than `crc32` for > 32 B  
**Superseded (ADR-012):** a non-cryptographic hash lets a crafted source share another's entry; `AstCache` is keyed by the source text, and the external cache of `KaririCodeCacheBridge` by SHA-224.  
**Δ correctness:** Collision probability reduced from 1/65536 to 1/2^64 per key pair  
**Ref:** Collet "xxHash" (2012); Appleby "MurmurHash" (2008)

#### GAP-9 · Source string retained in every cache entry
**Superseded (ADR-012):** the source is the key again, so a hit is exact; PHP shares the string with the caller, and a source is small next to its tree.  
**File:** `src/Optimization/AstCache.php`  
**Before:** `['ast' => ..., 'source' => $source, ...]` duplicated source in heap  
**After:** Only hash stored; source string released immediately  
**Δ memory:** −(avg_file_size × capacity) heap = up to −1.6 MB for 32-entry cache

#### GAP-10 · IIFE closures in `ExpressionParser::nud()` / `led()`
**File:** `src/Parser/Pratt/ExpressionParser.php`  
**Before:** 11 `(function() use(...){})()` in match arms — heap alloc + JIT barrier per call  
**After:** 11 private named methods — PIC inline-cached, zero allocation, JIT-transparent  
**Δ allocations:** −1.6 MB/parse-run (2000-line file, 8000 `parseExpression()` calls)  
**ADR:** ADR-006 §2  
**Ref:** Stogov "PHP 8.0 JIT" §3 (2019)

---

### 3.2 P1 — High (fixed in V4.0)

#### GAP-3 · `strlen($source)` in while-loop condition
**File:** `src/Optimization/IncrementalParser.php` — `expandToBoundary()`  
**Before:** `strlen()` evaluated on every forward iteration  
**After:** Hoisted to `$len` before loops  
**Δ time:** −4 ns × k per boundary-expansion call  
**ADR:** ADR-008 §3  
**Ref:** Boswell & Foucher "The Art of Readable Code" Ch. 12

#### GAP-4 · `in_array()` for boundary char detection
**File:** `src/Optimization/IncrementalParser.php` — `expandToBoundary()`  
**Before:** `in_array($char, [';','{','}',"\n"], true)` — O(4) linear scan per char  
**After:** `isset($boundarySet[$char])` where `$boundarySet = [';'=>true, ...]` — O(1)  
**Δ time:** 500 comparisons → 200 O(1) lookups per 200-char region  
**ADR:** ADR-008 §4  
**Ref:** PHP `zend_hash_find()`

#### GAP-4c · `in_array()` in `Token::isOneOf()`
**File:** `src/ValueObject/Token.php`  
**Before:** `in_array($this->kind, $kinds, true)` — variadic packs new array + O(n) scan  
**After:** `foreach ($kinds as $kind) { if ($this->kind === $kind) return true; }` — no alloc  
**ADR:** ADR-008 §5  
**Ref:** PHP RFC: Variadics

#### GAP-8 (cache key) — see §3.1

#### GAP-N1 · `substr()` per-char in `scanBlockComment()`
**File:** `src/Lexer/PhpLexer.php` — `scanBlockComment()`  
**Before:** `substr($source, $offset, 2) === '*/'` per character → O(h) allocations  
**After:** `strpos($source, '*/', $offset)` → 1 C call; tracking loop bounded to h  
**Δ time:** Same profile as GAP-5; ~600× faster for 200-line doc-blocks  
**ADR:** ADR-005 §4  
**Ref:** Dragon Book §3.8

#### GAP-N2 · `count($this->items)` in `DiagnosticBag::add()`
**File:** `src/Diagnostic/DiagnosticBag.php`  
**Before:** `count($this->items)` — `zend_hash_num_elements()` function call per add  
**After:** `$this->errors >= $this->max` — direct int comparison; semantics corrected  
**Δ time:** −5–8 ns × d per parse run; semantics correction (errors vs total items)  
**ADR:** ADR-007 §2

#### GAP-N3 · `strtolower()` re-evaluated per when-guard
**File:** `src/Parser/Pratt/ExpressionParser.php` — `nud()`  
**Before:** `strtolower($token->lexeme)` called once per `when` arm (3 times for `null`)  
**After:** Assigned in first arm; reused via `$lc ?? strtolower(...)` in subsequent arms  
**ADR:** ADR-006 §3

#### GAP-N4 · `empty(self::$table)` per token in `BindingPower`
**File:** `src/Parser/Pratt/BindingPower.php`  
**Before:** `empty(self::$table)` — `zend_hash_num_elements()` on every `left()`/`right()` call  
**After:** `private static bool $built` — single bool read, branch-predictor-friendly  
**Superseded (ADR-012):** the table is a typed class constant: no guard, no static state.  
**Δ time:** 24 000 redundant `empty()` calls eliminated per 2000-line parse run  
**ADR:** ADR-006 §4

#### GAP-12 · O(n) `array_filter()` in `DiagnosticBag::forPass()` / `errors()`
**File:** `src/Diagnostic/DiagnosticBag.php`  
**Before:** `array_filter()` over all items on every call → O(d × (P + 3)) per parse  
**After:** `$byPass[]` / `$errorItems[]` buckets; lookup is O(1) array read  
**ADR:** ADR-007 §3  
**Ref:** Knuth TAOCP Vol. 1 §2.2.5

---

### 3.3 P2 — Medium (fixed in V4.0)

#### GAP-11 · String-keyed `BindingPower` table (partial — note in ADR-006)
**Status:** Documented; mechanical fix deferred to v4.1  
**Before:** `$table[TokenKind::X->name]` — string hash lookup (djb2 + `strcmp`)  
**Planned:** Int-backed `TokenKind`; `$table[TokenKind::X->value]` — `zend_hash_index_find()`  
**Δ time (projected):** ~12 ns → ~3 ns per `left()`/`right()` call  
**Blocked by:** 35 match/switch sites across 8 source files; needs dedicated migration

---

## 4. V4.1 Performance Roadmap

Items identified during V4.0 analysis but deferred due to scope or risk.

### 4.1 GAP-11: TokenKind int backing (P0)

**Description:** Add `int` values to all `TokenKind` cases and rekey
`BindingPower::$table` by `$kind->value`. Requires coordinating:

- `BindingPower` (already planned)
- `StatementParser` (1 match)
- `ExpressionParser` (3 matches)
- `DeclarationParser` (5 matches)
- `PhpLexer::singleCharToken()` (1 match)
- `SynchronizationSet` (3 methods returning arrays)
- `ErrorRecovery` (2 switch blocks)
- `TokenCursor` (4 `==` comparisons)

**Estimated gain:** ~9 ns saved per expression token (3 `BindingPower` calls
× 3 ns), multiplied by ~8 000 expression tokens per 2000-line file = **72 µs**
per parse run.

**Risk:** High — mechanical but cross-cutting. Requires full test suite
re-run and a dedicated breaking-change migration for consumers using
`TokenKind::X->value` in their own serialisation.

### 4.2 GAP-N5: Newline-index table for line tracking (P1)

**Description:** Precompute a newline offset table from the source string
once at the start of lexing, replacing per-character `if ($c === "\n") { $line++; }`
branches with binary search (O(log n) per position, amortised by rare
line-number queries after the first lexing pass).

**Applicable to:** `scanInlineHtml()`, `scanBlockComment()`, and any future
scanner that needs line tracking over large spans.

**Estimated gain:** ~30% reduction in lexer time for files with large
comment/HTML blocks.

**Blocked by:** Requires `PhpLexer` to be initialised with the full source
before lexing begins, changing the current streaming-cursor model. Incompatible
with `TokenCursor::fromGenerator()` lazy mode unless the newline table is
built lazily on first use.

### 4.3 SynchronizationSet: static pre-built maps (P1)

**Done in 4.1.0 (ADR-012):** the three sets are typed class constants.

**Description:** `SynchronizationSet::topLevel()`, `statement()`, and
`expression()` reconstruct arrays on every call. During error recovery, these
methods are called in tight loops (once per skipped token). Converting to static
pre-built `isset()` maps eliminates repeated array construction.

**Estimated gain:** Minor — recovery is on the error path, not the hot path.
Expected <1% overall improvement. Low priority.

### 4.4 `Token::isOneOf()` for large sets: bitset encoding (P2)

**Description:** For callers that pass 5+ token kinds to `isOneOf()`,
a bitset over the `TokenKind` int values (post-GAP-11) would reduce
the check to a single `($bitmask >> $kind->value) & 1` operation.

**Applicable:** `KeywordMap` fallback checks; `ErrorRecovery` token-kind
tests.

**Blocked by:** Requires GAP-11 (int-backed `TokenKind`) as prerequisite.

---

## 5. Performance budget (V4.0 baseline)

Indicative figures on PHP 8.4 / OPcache enabled / JIT enabled, 2000-line file:

| Operation | V3.x (before opt.) | V4.0 (after opt.) | Δ |
|-----------|-------------------|-------------------|---|
| Lex 2000-line file | ~4.2 ms | ~1.8 ms | −57% |
| Parse (Pratt + RD) | ~3.1 ms | ~2.1 ms | −32% |
| Full 5-pass pipeline | ~9.8 ms | ~5.6 ms | −43% |
| Incremental re-parse (1-line edit) | ~1.1 ms | ~0.6 ms | −45% |
| DiagnosticBag `forPass()` × 5 | ~12 µs | ~0.2 µs | −98% |

> **Note:** These are indicative estimates derived from complexity analysis
> and per-operation profiling. Actual wall-clock times depend on JIT warmup,
> file structure, and hardware. Formal benchmarks should use
> `KaririCode\Bench\BenchmarkRunner` with `--iterations=1000 --warmup=50`.

---

## 5.1 Streaming cursor benchmark (2026-11-29)

ADR-013 replaces full token retention in PhpParser with a forward-only
window. Retention depends on lookahead and active marks; the previous
token remains accessible. Public cursors retain history by default.

Run each mode in a separate process using the same source size:

```bash
for size in 10000 50000; do
  for mode in history window parse; do
    php -d memory_limit=512M tools/quality/streaming-memory.php "$mode" "$size"
  done
done
```

The history and window modes consume the same token stream, hash token
kind, lexeme and byte spans, and record maximum buffered tokens. Full
parse additionally constructs and validates a complete AST. JSON records
include elapsed milliseconds, baseline and peak PHP heap, allocator peak
delta and Linux peak RSS (getrusage, including startup). These are
different measures; RSS must not be reported as PHP heap.

CI checks identical token digests and counts, a window of at most two
buffered tokens for this no-lookahead/no-mark workload, and a lower PHP
heap peak delta in window mode. The gate passed on
[run 46318069372](https://github.com/KaririCode-PHP/parser/actions/runs/46318069372).
Raw measurements are available in the streaming-memory artifact; no
unverified numeric speedup or memory reduction is claimed here.

This is a synthetic workload and does not establish a universal memory
bound or a comparative throughput advantage over other parsers.

## 5.2 Indexed native path benchmark (2026-12-02)

ADR-014 lexes sources of up to 64 KiB and 16,384 tokens with
`PhpToken::tokenize()`, keeps the tokens as columns and builds `Position`
and `Span` objects on demand. Budgeted parses and larger sources keep the
streaming path of §5.1.

Equivalence was checked before any timing: identical serialized ASTs and
ordered diagnostics against main on 828 files (the three corpora below
plus the test fixtures), identical budget checkpoints on 554 files,
identical token streams against `PhpLexer` on 22,260 files (87 declined,
none divergent) and 6,000 seeded mutations, and `NativeTokenStreamTest`
in the suite.

Wall-clock times come from `tools/quality/parser-benchmark.php`, one
engine per process, interleaved rounds (16 rounds of 5 samples per arm;
12 rounds with OPcache), on one 2-vCPU virtual machine with the process
pinned to one core, PHP 8.4.28 and 8.5.13 (NTS). Corpora: this package's
sources, nikic/php-parser's `lib` and Symfony components, files under
60 KB. nikic/php-parser 5.10 was installed separately.

```bash
php -d memory_limit=1G tools/quality/parser-benchmark.php kariricode <corpus> 5
php -d memory_limit=1G tools/quality/parser-benchmark.php nikic <corpus> 5
```

Minimum time in milliseconds, PHP 8.4 without OPcache:

| Corpus | main `b048412` | indexed native path | nikic/php-parser 5.10 |
|---|---|---|---|
| own | 383.4 | 160.3 | 171.1 |
| nikic | 188.1 | 77.4 | 81.6 |
| symfony | 202.6 | 83.5 | 91.1 |

Ratio to nikic/php-parser 5.10, minimum (median); below 1 is faster:

| Configuration | own | nikic | symfony |
|---|---|---|---|
| PHP 8.4 | 0.937 (0.926) | 0.948 (0.933) | 0.917 (0.881) |
| PHP 8.5 | 0.928 (0.967) | 0.981 (0.979) | 0.937 (0.917) |
| PHP 8.4, OPcache and JIT | 0.942 (0.914) | 0.925 (0.875) | 0.923 (0.841) |
| PHP 8.4, OPcache without JIT | 0.956 (0.938) | 0.974 (0.968) | 0.932 (0.927) |

Repeated runs moved these ratios by about two points, so the advantage
over nikic/php-parser is small and holds for these corpora on this host;
it is not a general claim. Valgrind Cachegrind counted 549.9 M
instructions per steady-state pass over every fourth corpus file; the
named arguments and complexity splits that Spec V4.3.3 requires account
for about 19 M of them.

## 5.3 Comments in the tree (2026-12-02)

ADR-015 keys comments by the token after them and lets each construct
claim its own with one array test. Valgrind Cachegrind, PHP 8.4.28 with
OPcache and without JIT, every corpus file under 60 KB parsed twice in one
process, against main `2504106`:

| Corpus | main | with comments | Difference |
|---|---|---|---|
| own | 2,739.6 M | 2,762.6 M | +0.84 % |
| nikic | 1,404.8 M | 1,424.6 M | +1.41 % |
| symfony | 2,905.4 M | 2,928.7 M | +0.80 % |

A synthetic class of 300 one-statement methods costs about 4,100
instructions per attached doc comment and 1,700 per method without one.
The first design, which bounded comments by token offsets and built
`Comment` values while parsing, cost +1.55 % to +2.76 %. Paired
wall-clock rounds on the same 2-vCPU machine moved by ±20 % per round,
with medians between +1 % and +5 %; they do not settle the figure.

## 5.4 Write contexts and deprecations (2026-12-03)

ADR-016 checks every write as PHP's compiler does and notes compile-time
deprecations while it parses; its amendment to ADR-015 lets a parameter
claim the comments PHP 8.6 binds to it. Valgrind Cachegrind, PHP 8.4.28
with OPcache and without JIT, every corpus file under 60 KB, against main
`d7b82e4`. A steady-state pass is the second pass of a process minus its
first; the first pass also compiles the parser's classes.

| Corpus | main, steady pass | this change | Difference | First pass |
|---|---|---|---|---|
| own | 1,304.1 M | 1,322.2 M | +1.39 % | +2.15 % |
| nikic | 637.9 M | 649.1 M | +1.76 % | +3.33 % |
| symfony | 1,386.2 M | 1,405.4 M | +1.39 % | +2.28 % |

Instructions per construct, measured on 300 and 600 repetitions of each
in one source:

| Construct | main | this change | Difference |
|---|---|---|---|
| `$x;` in a method | 23,134 | 23,254 | +120 |
| `$name = $value;` in a method | 47,510 | 48,501 | +991 |
| `$this->name = $name;` in a method | 62,733 | 65,658 | +2,925 |
| `use Foo\BarN;` | 41,302 | 42,940 | +1,638 |
| `function fN(int $a, string $b) {}` | 130,859 | 132,582 | +1,723 |
| `class CN { }` | 36,588 | 40,212 | +3,624 |

An earlier draft cost +6.0 % on the nikic corpus. What brought it down:
one map of waiting `&` operands, appends and `list()` literals, keyed by
object id, which the parser tests for emptiness before it calls in (the
three lists before it took three tests after every statement); a
variable other than `$this` and `$GLOBALS` takes a write without a call;
the walk down a write target's chain inline in `WriteTargets::verdict()`;
no named arguments on the calls each assignment makes; reserved class,
function and import names compared with the lowercase name before a call;
constructor and destructor bodies entered while they are parsed instead
of walked after their class (a generator walk cost about 35,000
instructions per constructor of three statements); parameter lists
scanned for deprecations only when a parameter has a default; and the
comments before a parameter's attribute groups taken while the groups
are parsed, instead of a list of their starts kept for every call.

Measurement note: the harness must load `ctype`. The parser calls
`ctype_alpha()`, `ctype_digit()` and `ctype_alnum()`, which `composer.json`
does not declare; under `php -n` without the extension the first
interpolated string ends the run, and a count then measures only the
compilation of the parser.

Wall-clock rounds on the same 2-vCPU machine, PHP 8.4 without OPcache,
pinned to one core, alternating main and this change (ABBA, the minimum
of eight samples per process, eight rounds per corpus), put this change
between +2 % and +10 % behind main, with swings of the same size between
runs. Cachegrind's cache and branch simulation of two passes over the
nikic corpus shows +2.2 % instructions, +4.7 % mispredicted branches and
+6.3 % L1 data misses, which places the cycle cost near +3 % to +4 %: the
checks add calls and branches the interpreter predicts less well than
its own dispatch. In three-way rounds with nikic/php-parser v5.9.0 on
all three corpora, with and without OPcache, this change stayed ahead of
nikic/php-parser in every round's minimum (ratios 0.79 to 0.92).

## 5.5 Conformance corpus fixes (2026-12-03)

The fixes of the conformance corpus (`docs/quality/conformance.md`) add a
flag saved and restored around each function body (by-reference returns),
a call per `use` item, a check after `clone(`, and map lookups after
`yield` and `exit`; the lexer changes run inside interpolations and on
names that start with `b`. Valgrind Cachegrind, PHP 8.4.28 with OPcache
and without JIT, every corpus file under 60 KB, against main `0983804`:

| Corpus | main, steady pass | this change | Difference | First pass |
|---|---|---|---|---|
| own | 1,321.3 M | 1,323.5 M | +0.17 % | +0.33 % |
| nikic | 649.0 M | 650.4 M | +0.23 % | +0.51 % |
| symfony | 1,405.1 M | 1,407.7 M | +0.18 % | +0.29 % |

## 5.6 Conformance follow-ups (2026-12-03)

The follow-ups (`86fe54c`) scan numbers in one pass that stops where
Zend's scanner stops, check each name and each token for
`__halt_compiler()`, and let the projection take the engine's number
token as it is instead of scanning it again. Same measurement, against
main `bd1c8c6`:

| Corpus | main, steady pass | this change | Difference | First pass |
|---|---|---|---|---|
| own | 1,324.1 M | 1,322.3 M | −0.14 % | +0.06 % |
| nikic | 650.5 M | 649.3 M | −0.19 % | +0.12 % |
| symfony | 1,407.7 M | 1,406.5 M | −0.09 % | +0.06 % |

## 5.7 Conformance round 3 (2026-12-03)

The third round (`99d36c9`) tests the first byte of each number literal
for a legacy octal, looks up each binary operator in the short-circuit
map, folds the left side of `&&`, `||`, `and` and `or` and keeps the
truth of the last one (a chain costs one fold per operator), checks a
string literal only when it is not a plain double-quoted string or holds
`\u{`, and checks the indentation of each heredoc the interpolation scan
reads. Same measurement, against main `a966dc7`:

| Corpus | main, steady pass | this change | Difference | First pass |
|---|---|---|---|---|
| own | 1,322.9 M | 1,325.8 M | +0.22 % | +0.52 % |
| nikic | 649.4 M | 651.3 M | +0.29 % | +0.74 % |
| symfony | 1,406.5 M | 1,406.4 M | −0.00 % | +0.36 % |

Drafts of the round were quadratic and are gone: folding the left side of
every operator anew cost n²/2 folds for a chain of n `&&` (66 s for 10,000
operators; 0.4 s for 20,000 now), and snapshotting every waiting `&`
operand at each decided operand cost their product (10.4 s for 10,000 of
each in one array literal; 1.7 s for 20,000 of each now, linear).

## 5.8 The height of the tree (2026-12-03)

The bound on operator chains (ADR-012 amendment) costs a frame of
`ExpressionParser::parse()` one comparison when its operand is a leaf,
and a save, a reset and a read of the count around an operand with
something below it; each node the infix loop builds costs a reset, a
`max()` and a comparison, and so does each step of the tail of
`clone (…)` and of the class reference of `new`. Valgrind Cachegrind,
PHP 8.4.28 with OPcache and without JIT, parse only, every file under
60 KB of the local snapshots of the corpora (own: 276 files, nikic: 268,
symfony: 125; the own and nikic snapshots are not §5.7's, so compare
within the table), against main `b410802`:

| Corpus | main, steady pass | this change | Difference | First pass |
|---|---|---|---|---|
| own | 2,680.5 M | 2,712.2 M | +1.18 % | +1.12 % |
| nikic | 1,320.5 M | 1,334.7 M | +1.07 % | +0.97 % |
| symfony | 1,412.4 M | 1,430.4 M | +1.27 % | +1.15 % |

## 5.9 The walk before an external cache (2026-12-04)

`KaririCodeCacheBridge::put()` walks the tree once before it hands it to
an external cache (ADR-012 amendment): a cast to array per object and
nonempty array, a span counted without one. The cost falls on writes to
the cache, not on parsing. Valgrind Cachegrind, PHP 8.4.28 with OPcache
and without JIT, the files of §5.8; the pass is the second of two over
the corpus (a run of two passes less a run of one), and the walk visits
each tree of that pass, so the columns do not compare with §5.8's:

| Corpus | Pass | Walk | Walk / pass |
|---|---|---|---|
| own | 1,339.9 M | 302.0 M | 22.5 % |
| nikic | 658.9 M | 146.2 M | 22.2 % |
| symfony | 704.5 M | 162.8 M | 23.1 % |

In wall time, on the same files and configuration, the walk takes 15.8 %
of a pass and `serialize()` 19.6 %.

## 5.10 Spans around parentheses (2026-12-04)

A node built on a parenthesized operand covers the parentheses (ADR-001
amendment). The infix rules start their node where `parse()` saw the
operand start: the span of the leaf a fast path consumed, or else the
operand's `extent()`, asked once, at the first operator. A right operand
covers parentheses when it is the last parenthesized expression
`parseGrouping()` built, which an identity comparison tells; the other
sites, colder, call `extent()`. Same measurement as §5.8, against main
`c5448e1`:

| Corpus | main, steady pass | this change | Difference | First pass |
|---|---|---|---|---|
| own | 2,763.8 M | 2,791.7 M | +1.01 % | +0.99 % |
| nikic | 1,363.4 M | 1,374.4 M | +0.81 % | +0.82 % |
| symfony | 1,457.4 M | 1,470.4 M | +0.89 % | +0.88 % |

The first draft asked every operand of every such node for its extent
through a static helper, `attribute()` and `span()`: +2.94 % on own, +2.49 %
on nikic, +2.81 % on symfony. A user call there costs about 1,300
instructions, and the own corpus makes 33,378 of those requests per pass;
the parenthesized operands among them are 254. `Node::extent()` alone,
one call instead of three, cost +1.82 % on own.

## 5.11 Lazy span positions (2026-12-04)

A span the parser builds holds its two byte offsets and builds `start`
and `end` on their first read (ADR-020). Valgrind Cachegrind, PHP 8.4.28
with OPcache and without JIT, parse only, every file under 60 KB of the
local snapshots of the corpora (own: `src` at `e66b353`, 308 files, for
both columns; nikic: 268; symfony: 360), steady pass (a run of a warm-up
and two passes less a run of a warm-up and one), against main `e66b353`:

| Corpus | main, steady pass | this change | Difference | nikic/php-parser 5.10.0 |
|---|---|---|---|---|
| own | 1,867.9 M | 1,508.6 M | −19.23 % | 2,051.9 M |
| nikic | 678.6 M | 548.9 M | −19.11 % | 752.1 M |
| symfony | 2,552.1 M | 2,039.2 M | −20.10 % | 2,785.3 M |

Instructions understate the time against nikic/php-parser: main ran 8 to
10 % fewer instructions than it and took 7 to 19 % more time (ADR-020,
Measurements). With the cache simulation on (nikic corpus, same steady
pass), this change misses the first-level data cache 8.65 M times against
nikic/php-parser's 6.47 M, while executing 27 % fewer instructions.
Without OPcache both run about 5 % more instructions, and the ratio
barely moves (0.727 against 0.730).

## 5.12 Work the projection and the deprecation check can rule out (2026-12-05)

Three changes found with a Cachegrind profile by C function. PHP writes a
typed property that is still uninitialized through
`zend_std_write_property()`, about 95 instructions more than the inline
path: the blank span of ADR-020 now starts with its offsets set, and each
copy `over()` makes writes them inline (190 instructions less per copy).
The projection maps `T_LNUMBER` (always an integer literal) through its
table, reads the table once per token, sends `T_NAME_QUALIFIED` and
`T_NAME_FULLY_QUALIFIED` straight to `name()` and calls the spelled-cast
check only when a cast spelling follows the `(`. And the deprecation of
type names `_`, `let` and `is` returns at once for an unqualified name
longer than three bytes while no import of the namespace names one of
them. Same tokens, trees and diagnostics as main on 9,120 files of the
toolchain's vendor and the frozen own corpus (`lexer-identity.php`
digests). The corpora and protocol of the instruction gate (ADR-021),
KaririCode's steady pass, against main `a7977ad`:

| Corpus | main | this change | Difference | Ratio to nikic/php-parser |
|---|---|---|---|---|
| own (`e66b353`) | 1,509.8 M | 1,477.1 M | −2.16 % | 0.7358 → 0.7199 |
| nikic | 549.1 M | 537.2 M | −2.15 % | 0.7301 → 0.7143 |
| symfony | 2,040.6 M | 1,993.7 M | −2.30 % | 0.7326 → 0.7158 |

What the profile also shows, and this change leaves: named arguments
cost 1.9 % of the instructions (`zend_handle_named_arg()`, ARFA §30),
class-typed parameters and return types 3.5 %, the first write of the
promoted readonly properties of each AST node about 1.8 %. Without
OPcache the first-level data cache misses grow 13 % for this parser and
6 % for nikic/php-parser; 45 % of this parser's read misses fall in the
VM's dispatch loop (`execute_ex()`), where it reads opcodes and their
operands. Its larger code is the likely price the plain lanes of the
competition show.

## 5.13 What the tracing JIT does not compile (2026-12-05)

Under the tracing JIT both parsers run about 400 M instructions per steady
pass over the nikic corpus (Callgrind, PHP 8.4, `opcache.jit=tracing`),
and this parser took about 25 % more time: 35 % of nikic/php-parser's
instructions ran in compiled traces, 20 % of this parser's. ADR-022 lists
the causes and the changes: positional arguments on the syntax pass's
private calls and node constructors (an erratum to Spec V4.3.3 §30), no
`finally` block on the Pratt, statement and type frames, `isset()`
instead of `??` and an explicit null test instead of `?->` where they run
per token, a packed kind table, and no inner loop inside the lexer's.

Callgrind under the JIT, one steady pass over the nikic corpus, by where
the instructions run:

| | main | this change |
|---|---|---|
| All | 403.0 M | 381.1 M |
| Compiled traces | 82.1 M | 81.3 M |
| Interpreter and its handlers | 47.7 M | 36.4 M |
| Named-argument handling | 10.9 M | 0.6 M |
| Hash and array operations | 34.7 M | 37.2 M |
| Class type checks | 30.9 M | 31.0 M |
| Object creation and release | 45.7 M | 45.7 M |

On the Symfony corpus (Cachegrind, same protocol), a steady pass under the
JIT runs 1,527.9 M instructions on main and 1,445.4 M with this change
(−5.4 %).

The instruction gate's corpora and protocol (ADR-021), without the JIT,
KaririCode's steady pass against main `d33b7b7`:

| Corpus | main | this change | Difference | Ratio to nikic/php-parser |
|---|---|---|---|---|
| own (`e66b353`) | 1,477.1 M | 1,447.3 M | −2.02 % | 0.7199 → 0.7053 |
| nikic | 537.2 M | 524.2 M | −2.43 % | 0.7143 → 0.6970 |
| symfony | 1,993.7 M | 1,937.1 M | −2.84 % | 0.7158 → 0.6955 |

Wall-clock time under the JIT, fastest sample of eight interleaved rounds
per tree on the development sandbox, against main: 0.92 to 0.98 on PHP
8.5 and 8.6 and on PHP 8.4's own and nikic corpora. On PHP 8.4's Symfony
corpus three runs gave 0.92, 1.06 and 1.08; the fastest sample of the
same tree varied by up to 36 % between processes there, and the
instruction count above is the measure to trust. Against nikic/php-parser in the same rounds: 0.91 to
0.99 on PHP 8.6, 0.90 to 1.08 on PHP 8.5, 1.09 to 1.29 on PHP 8.4.

The JIT's budget of exit counters (`opcache.jit_max_exit_counters`,
8,192 by default in the PHP Manual's OPcache runtime configuration) runs
out on the Symfony corpus and PHP 8.4, on main and with this change, and
the JIT then refuses 480 traces of the syntax pass (nikic/php-parser:
173), most of them in the Pratt loop, the expression operands and the
statement dispatch. A budget eight times larger, with eight times the
root traces, made neither parser faster on the development sandbox, so
the budget is not what holds the parser back; §5.14 measures what does.

## 5.14 Where the time goes under the JIT (2026-12-05)

Cachegrind with cache and branch simulation, PHP 8.4, `opcache.jit=tracing`,
one steady pass over the nikic corpus:

| | This parser | nikic/php-parser |
|---|---|---|
| Instructions | 381.4 M | 407.5 M |
| First-level instruction-cache misses | 5.31 M | 3.51 M |
| First-level data-cache misses (reads and writes) | 5.35 M | 5.24 M |
| Conditional branches mispredicted | 4.90 M | 6.06 M |
| Indirect branches mispredicted | 1.01 M | 0.80 M |
| Instructions in compiled traces (Callgrind) | 81.3 M | 141.5 M |

This parser runs fewer instructions, but fewer of them in compiled traces
and half again as many instruction-cache misses: its work is spread over
more of the engine's helpers. Calls per steady pass (Callgrind):

| Engine helper | This parser | nikic/php-parser |
|---|---|---|
| Class type check of an argument or return value (`zend_check_user_type_slow()`) | 397 K | 41 K |
| Typed property write check (`zend_verify_property_type()`) | 381 K | 246 K |
| Object creation (`zend_objects_new()`) | 169 K | 143 K |
| Object copy (`zend_objects_clone_members()`, `Span::over()`) | 36 K | 0 |
| Class constant or enum case fetch (`ZEND_FETCH_CLASS_CONSTANT` handlers, not compiled by PHP 8.4's JIT) | 179 K | 17 K |

The class type checks come from native types on the cursor's methods,
the node constructors and the span factories; native types stay. One of
the property checks was avoidable: a property typed `self` has its type
name resolved on every write, and PHP 8.4 compared it with `self`
ignoring case each time (`zend_binary_strcasecmp()`, 34.7 K calls per
steady pass, one per `Span::over()`). `Span::$blank` is now typed
`?Span`, and the two `self`-typed properties of the inheritance shapes
name their class too; the comparison no longer runs. Under the JIT, on
the nikic corpus, 0.65 % fewer instructions; without it, 0.48 % to
0.52 % fewer on the instruction gate's three corpora. The return type
`self` of `Span::over()` caused none of these calls: a parameter or
return type keeps the class it resolves in a cache slot.

Measured under the JIT on the nikic corpus and not adopted:

| Change | JIT | Without the JIT | Reason |
|---|---|---|---|
| No `readonly` on the AST's private properties | +2.09 % | not measured | more instructions |
| `public` instead of `public private(set)` on the cursor, the span, the Pratt group and the diagnostic bag | −1.51 % | not measured | opens properties of `@api` classes to writes from outside |
| The lexer's columns sized up front, written by index and sliced | +0.06 % | +1.59 % | no gain with the JIT, a loss without |
| `isset()` and a read instead of `??` in the cursor's per-call reads | +0.61 % | +1.10 % | a loss in both modes |

## 6. Non-optimisation constraints

The following patterns appear sub-optimal on inspection but are **intentionally
left unchanged**:

| Pattern | Location | Reason to keep |
|---------|----------|---------------|
| `substr($source, $start, $offset - $start)` for lexemes | All scanners | Unavoidable — must materialise the lexeme string for the Token value object |
| `strtolower()` in `KeywordMap::lookup()` call-site | `PhpLexer::tokens()` | Called once per identifier; identifier normalisation is a hard lexer requirement |
| `new Token(...)` per emitted token | `PhpLexer::tok()` | Unavoidable on the streaming path — each token is a value object. The indexed native path (§5.2, ADR-014) keeps tokens as columns and builds a `Token` only on request |
| `Span::merge()` in every AST node constructor | Expr/Stmt/Decl parsers | Unavoidable on the streaming path; on the indexed native path spans travel as handles and `TokenCursor::join()` reproduces `Span::merge()` |

---

## 7. How to add a new gap

1. Profile the change using `KaririCode\Bench` with a representative corpus.
2. Confirm asymptotic regression with the literature (cite a primary source).
3. Add an entry to §3 with the ID, file, before/after, Δ, and reference.
4. If architectural, open an ADR (next available number in `docs/ADR/`).
5. Cross-reference this SPEC from the ADR and from the code comment at the
   fix site.

---

## 8. References

### Books
- Aho, Lam, Sethi, Ullman — *Compilers: Principles, Techniques, and Tools*
  §3.3, §3.8 (2nd ed., Addison-Wesley, 2006)
- Cormen, Leiserson, Rivest, Stein — *Introduction to Algorithms* §10.1
  (4th ed., MIT Press, 2022)
- Knuth, Donald — *The Art of Computer Programming* Vol. 1 §2.2.5
  (3rd ed., Addison-Wesley, 1997)
- Boswell, Dustin & Foucher, Trevor — *The Art of Readable Code* Ch. 12
  (O'Reilly, 2011)
- Nystrom, Robert — *Crafting Interpreters* §17 (craftinginterpreters.com, 2021)

### Papers
- Stogov, Dmitry — *PHP 8.0 JIT* (php.net/releases/8.0/en.php, 2019)
- Collet, Yann — *xxHash: Extremely fast hash algorithm* (github.com/Cyan4973/xxHash, 2012)
- Appleby, Austin — *MurmurHash* (github.com/aappleby/smhasher, 2008)
- Sleator & Tarjan — *Amortized efficiency of list update and paging rules*
  (CACM 28(2), 1985)

### Implementations / Standards
- PHP Manual — *OPcache Runtime Configuration* (php.net/manual/en/opcache.configuration.php): the JIT's directives and their defaults
- Popov, Nikita — *PHP Internals Book* (nikic.github.io)
- glibc `memmem()` — SSE4.2/AVX2 implementation (sourceware.org/git/glibc)
- PHP RFC: Variadics — `wiki.php.net/rfc/variadics`
- PHP manual — `array_fill()`, `array_key_first()`, `hash()`, `strpos()`

### ADRs (this project)
- ADR-005 — Lexer Hot-Path Optimisations (GAP-1, GAP-5, GAP-N1)
- ADR-006 — Pratt Engine IIFE Elimination (GAP-10, GAP-N3, GAP-N4)
- ADR-007 — DiagnosticBag O(1) Bucket Architecture (GAP-N2, GAP-12)
- ADR-008 — Incremental Pipeline O(1) Structures (GAP-2, GAP-3, GAP-4, GAP-4c)
- ADR-013 — Streaming Cursor and Cooperative Resource Budgets (§5.1)
- ADR-014 — Indexed Native Path (§5.2)
- ADR-020 — Lazy Span Positions (§5.11)
