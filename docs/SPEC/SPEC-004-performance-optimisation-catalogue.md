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
**File:** `src/Core/Lexer/PhpLexer.php` — `scanInterpolatedStringFull()`  
**Before:** `$flush = function(...) use (...) {}` allocated per string → O(s) closures per file  
**After:** `flushEncapsedSegment()` private named method, zero allocation  
**Δ allocations:** −s × ~320 B per parse run (s = string count)  
**ADR:** ADR-005 §3  
**Ref:** Stogov "PHP 8.0 JIT" (2019)

#### GAP-2 · `array_shift()` in `TokenBuffer`
**Withdrawn (ADR-012):** nothing used `TokenBuffer`, and 4.1.0 removes it.  
**File:** `src/Core/Token/TokenBuffer.php` (removed)  
**Before:** `array_shift()` on overflow → O(n) `memmove` of entire buffer zval[]  
**After:** Circular ring buffer with `$head`/`$tail`/`$count` → O(1) push/get/clear  
**Δ time:** ~144 B memmove eliminated per overflow (capacity=10)  
**ADR:** ADR-008 §2  
**Ref:** CLRS *Introduction to Algorithms* §10.1

#### GAP-5 · `substr()` per-char in `scanInlineHtml()`
**File:** `src/Core/Lexer/PhpLexer.php` — `scanInlineHtml()`  
**Before:** `while ... substr($source, $offset, 2) !== '<?'` → O(h) allocations + O(h) comparisons  
**After:** `strpos($source, '<?', $offset)` → 1 C/SIMD call; tracking loop bounded to h  
**Δ time:** ~600× faster for 10 KB HTML blocks; O(h) → O(1) + O(h) for line tracking  
**ADR:** ADR-005 §2  
**Ref:** Aho et al. "Dragon Book" §3.8; glibc `memmem()` SSE4.2/AVX2

#### GAP-7 · O(n) LRU eviction in `AstCache`
**File:** `src/Core/Optimization/AstCache.php`  
**Before:** `foreach` over all entries comparing `accessTime` → O(capacity) per eviction  
**After:** PHP insertion-ordered array as LRU queue; `array_key_first()` eviction → O(1)  
**Δ time:** O(32) → O(1) per cache eviction; negligible in absolute terms but correct  
**Ref:** Knuth TAOCP Vol. 1 §2.2.5; Sleator & Tarjan CACM 1985

#### GAP-8 · `crc32()` as cache key
**File:** `src/Core/Optimization/AstCache.php`  
**Before:** `crc32($source)` — 32-bit output, birthday collision at ~65 536 inputs  
**After:** `hash('xxh3', $source)` — 64-bit, non-cryptographic, faster than `crc32` for > 32 B  
**Superseded (ADR-012):** a non-cryptographic hash lets a crafted source share another's entry; `AstCache` is keyed by the source text, and the external cache of `KaririCodeCacheBridge` by SHA-224.  
**Δ correctness:** Collision probability reduced from 1/65536 to 1/2^64 per key pair  
**Ref:** Collet "xxHash" (2012); Appleby "MurmurHash" (2008)

#### GAP-9 · Source string retained in every cache entry
**Superseded (ADR-012):** the source is the key again, so a hit is exact; PHP shares the string with the caller, and a source is small next to its tree.  
**File:** `src/Core/Optimization/AstCache.php`  
**Before:** `['ast' => ..., 'source' => $source, ...]` duplicated source in heap  
**After:** Only hash stored; source string released immediately  
**Δ memory:** −(avg_file_size × capacity) heap = up to −1.6 MB for 32-entry cache

#### GAP-10 · IIFE closures in `ExpressionParser::nud()` / `led()`
**File:** `src/Core/Parser/Pratt/ExpressionParser.php`  
**Before:** 11 `(function() use(...){})()` in match arms — heap alloc + JIT barrier per call  
**After:** 11 private named methods — PIC inline-cached, zero allocation, JIT-transparent  
**Δ allocations:** −1.6 MB/parse-run (2000-line file, 8000 `parseExpression()` calls)  
**ADR:** ADR-006 §2  
**Ref:** Stogov "PHP 8.0 JIT" §3 (2019)

---

### 3.2 P1 — High (fixed in V4.0)

#### GAP-3 · `strlen($source)` in while-loop condition
**File:** `src/Core/Optimization/IncrementalParser.php` — `expandToBoundary()`  
**Before:** `strlen()` evaluated on every forward iteration  
**After:** Hoisted to `$len` before loops  
**Δ time:** −4 ns × k per boundary-expansion call  
**ADR:** ADR-008 §3  
**Ref:** Boswell & Foucher "The Art of Readable Code" Ch. 12

#### GAP-4 · `in_array()` for boundary char detection
**File:** `src/Core/Optimization/IncrementalParser.php` — `expandToBoundary()`  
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
**File:** `src/Core/Lexer/PhpLexer.php` — `scanBlockComment()`  
**Before:** `substr($source, $offset, 2) === '*/'` per character → O(h) allocations  
**After:** `strpos($source, '*/', $offset)` → 1 C call; tracking loop bounded to h  
**Δ time:** Same profile as GAP-5; ~600× faster for 200-line doc-blocks  
**ADR:** ADR-005 §4  
**Ref:** Dragon Book §3.8

#### GAP-N2 · `count($this->items)` in `DiagnosticBag::add()`
**File:** `src/Core/Diagnostic/DiagnosticBag.php`  
**Before:** `count($this->items)` — `zend_hash_num_elements()` function call per add  
**After:** `$this->errors >= $this->max` — direct int comparison; semantics corrected  
**Δ time:** −5–8 ns × d per parse run; semantics correction (errors vs total items)  
**ADR:** ADR-007 §2

#### GAP-N3 · `strtolower()` re-evaluated per when-guard
**File:** `src/Core/Parser/Pratt/ExpressionParser.php` — `nud()`  
**Before:** `strtolower($token->lexeme)` called once per `when` arm (3 times for `null`)  
**After:** Assigned in first arm; reused via `$lc ?? strtolower(...)` in subsequent arms  
**ADR:** ADR-006 §3

#### GAP-N4 · `empty(self::$table)` per token in `BindingPower`
**File:** `src/Core/Parser/Pratt/BindingPower.php`  
**Before:** `empty(self::$table)` — `zend_hash_num_elements()` on every `left()`/`right()` call  
**After:** `private static bool $built` — single bool read, branch-predictor-friendly  
**Superseded (ADR-012):** the table is a typed class constant: no guard, no static state.  
**Δ time:** 24 000 redundant `empty()` calls eliminated per 2000-line parse run  
**ADR:** ADR-006 §4

#### GAP-12 · O(n) `array_filter()` in `DiagnosticBag::forPass()` / `errors()`
**File:** `src/Core/Diagnostic/DiagnosticBag.php`  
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

## 5.15 Deep performance investigation (2026-12-08)

Baseline `87c9d353b82bae6e87dc707d0ba39d77f5b71dff`. Integrated source
and benchmark revision `5c12a7d72fad682db230368d5f26d314ca8f7de0`.
The experiment IDs below refer to the original measurement commits. The
consolidated source tree is recorded in the acceptance follow-up.
The tests, generated workloads and profilers ran on Debian 13 x86-64,
an AMD EPYC 9V74 guest with three visible CPUs, a two-CPU quota and an
8 GiB cgroup memory limit. The locked dependencies were
`kariricode/contract` 2.12.2, `kariricode/exception` 2.0.2 and
`nikic/php-parser` 5.10.0 (`95d3450d7b8421795182fb4e310aa3c949423fa7`).
Composer 2.11.3, kcode 1.3.1 and Valgrind 3.24.0 were used.
The PHP hosts were Debian PHP 8.4.27 and php-builder's NTS PHP 8.4.28,
8.5.13 and 8.6.0. The comparison ran plain CLI, OPcache with the JIT
buffer disabled, and tracing JIT with a 128 MiB buffer. Each tracing lane
reported `opcache_get_status(false)['jit']['on'] === true`. The host
version and the parser target are independent. The syntax benchmark
uses the default target, PHP 8.6, with binding and type checking disabled.

### Confirmed causes and isolated results

| ID and candidate | Root cause and change | Paired observations |
|---|---|---|
| P0.1 · `3316661` | `StringInterpolation::position()` copied and re-scanned prefixes. At fixed interpolation density, total scanned bytes were quadratic. `InterpolationSource` indexes the line and its starting byte every 1,024 bytes as needed. Each lookup scans at most one block after indexing it. The total work is O(bytes + lookups) for fixed block size, and the index stores at most 1 + floor(bytes / 1,024). | Simple CRLF interpolation at 16,000 and 32,000 parts took 535 and 1,938 ms on main, and 183 and 351 ms with the sparse index. The last doubling's empirical exponent fell from 1.86 to 0.94. At 32,000 parts on one line, 897 → 354 ms. |
| P0.2 · `22a00eb` | `PhpLexer::fragment()` separately re-scanned the prefix to initialize relative coordinates. The existing fragment context now carries the relative position from the same index. A fresh lexer still owns each fragment, and the lexer's diagnostic coordinates and budget checkpoint anchor keep their prior meanings. | At 32,000 braced interpolations, the P0.1-only median was 858 ms single-line and 2,346 ms CRLF. Sharing the index gave 684 and 733 ms. The CRLF candidate doubled from 318 to 733 ms from 16,000 to 32,000. |
| P0.3 · `6daa45a` | `LiteralRules::body()` scanned every interpolation range for each heredoc body line. It now advances over ordered ranges once. The membership walk changes from O(lines × ranges) to O(lines + ranges). The same strict endpoint comparisons determine whether the line starts inside interpolation code. | At 4,000 and 8,000 indented heredoc lines, indentation alone took 592 and 2,391 ms before, and 1.28 and 2.44 ms after. At 8,000 lines, the full parse moved from 2,846 to 192 ms with a matching serialized AST digest. Peak allocated PHP heap remained 16 MiB. |
| P2.1 · `f76ac06` | A custom indexed probe with a lexical diagnostic could continue buffering an entire suffix before transactional replay. It now declines upon the first yielded token for which the private bag has a diagnostic. | Two reversed-order rounds on an early-error file gave medians of 232–234 ms before and 132–170 ms after. The late-error and clean custom-fallback rounds overlapped. Early-error heap fell from 14 MiB to 12 MiB. |
| P2.3 · `5c12a7d` | `NativeTokenStream::project()` searched the same line prefix at each block comment. It now looks back once per commented line, using Zend's line numbers after the existing bare-CR exclusion. The searched ranges on distinct lines are disjoint. | 8,000 comments on one line took 12.3–12.5 ms before and 1.72–1.76 ms after. In the seven-pass simulated profile including startup, 474.92 → 302.42 M instructions, 23.20 → 2.34 M first-level data misses, and 4.73 → 4.02 M branch mispredictions. At one comment per line, 741.82 → 744.71 M instructions (+0.39%). |

Timings in this table are isolated PHP 8.4.27 process medians. The
interpolation and heredoc runs used two warm-up passes and seven measured
passes. CPU affinity was fixed, with baseline and candidate order
reversed at different input sizes. CPU quota throttling remained visible.
For example, the 32,000-part CRLF sparse candidate ranged from 338 to
477 ms, and its baseline ranged from 1,821 to 2,269 ms. At seven samples,
nearest-rank P95 and P99 both equal the maximum. The table describes
pathological inputs, and each row has its own comparison point.

A per-lexeme `SourceLines` trial also removed repeated scans. On a
4 MiB LF-heavy quoted string with one interpolation, the original,
full line index and sparse index used 20.0, 204.0 and 16.0 MiB PHP heap,
and approximately 35, 156 and 32 MiB RSS. The per-line index variant was
rejected for that memory amplification. The chosen index keeps anchors
when position requests move backward, for example from a parsed
interpolation to its preceding literal. Its overhead is one parse-local
object, a small index and bounded local scans. Absolute positions still
use byte columns and LF line breaks, including CRLF input.

### Investigation checklist

The revision for unchanged experiments is the baseline or its
production-equivalent scratch copy. Scratch candidates were evaluated
in isolation and kept out of the production tree.

| ID | Decision | Workload, evidence and remaining question |
|---|---|---|
| P0.1 | ACCEPTED | Simple and braced interpolation, single-line and CRLF, 100 through 32,000 occurrences. Serialized trees matched. Full line index rejected on heap use. A pure sequential cursor was not tested independently. |
| P0.2 | ACCEPTED | Same braced workloads, compared with P0.1 alone. Serialized trees matched. The relative position is shared, and lexer instances remain isolated. |
| P0.3 | ACCEPTED | Indented heredoc with one interpolation per line. Isolated indentation and complete parses agreed. Other superlinear candidates need independent reproductions. |
| P1.1 | DEFERRED | At 5,001, 50,001 and 250,001 tokens, the streaming window retained one token and used a constant 583,328 bytes above initial live heap. Full token history at 250,001 tokens used 128,988,864 extra bytes. Digests matched. Lazy streaming positions need evidence that retained ASTs can avoid retaining entire lexer sources. |
| P1.2 | INCONCLUSIVE | On a 128 KiB streaming case, reading every node span added roughly 11 ms to the 187 ms median parse in the same run. A scratch reflection-based allocation took 8.02 vs 7.54 ms parse-only and 13.98 vs 13.71 ms with position traversal on a 32 KiB indexed input. Both used 12 MiB peak heap. Retain the clone factory. |
| P1.3 | DEFERRED | A scratch single-clone grouping implementation gave 14.51 vs 15.04 ms parse-only on one 32 KiB expression workload and used the same 14 MiB heap. The isolated synthetic sample gives insufficient evidence for another node API. |
| P2.1 | ACCEPTED | Early/late lexical errors and clean custom fallback. Early failure avoided suffix buffering. Recovered AST, comments and ordered diagnostics matched forced streaming and the baseline. |
| P2.2 | DEFERRED | At the exact indexed token boundary, 16,383/16,384/16,385 tokens took 38/38/172 ms and 12/12/16 MiB heap in the diagnostic run. The 65,535/65,536/65,537-byte workload gave 18/18/12 MiB heap and crossed the source-byte cap. Fixed bounds still limit allocation; adaptive policies remain unmeasured. |
| P2.3 | ACCEPTED | Native line-start reuse, with byte positions compared against the streaming lexer. A `token_get_all()` adapter that rebuilt PhpToken records took 2.75 vs 1.61 ms on the same-line-comment workload and increased the real package run’s peak heap from 8 to 10 MiB. A projection native to the alternate representation remains untested. |
| P3.1 | INCONCLUSIVE | JIT activation verified on all three runtime minors. Callgrind and trace abort output collected. The trace data below applies to the measured build and corpus. |
| P3.2 | REJECTED | Enum identity in statement dispatch gave 267 vs 264 ms with OPcache and 199 vs 196 ms with tracing on the nikic corpus. The plain result favored the trial in a noisy round. No consistent end-to-end win or numeric token representation was established. |
| P3.3 | REJECTED | Indexed-only lazy statement peek gave 265 vs 264 ms with OPcache and 203 vs 196 ms with tracing on the same corpus. The trial kept eager streaming reads to preserve diagnostic and cancellation timing. |
| P3.4 | DEFERRED | The native profiles quantify typed checks and object work. No call-boundary rewrite was validated across all modes. |
| P4.1 | INCONCLUSIVE | PHP 8.4, 8.5 and 8.6 targets were exercised on the same host. The 128 KiB test did not isolate a useful compatibility-walk change. The existing fresh-tree PHP 8.6 feature flag and conservative cached/budgeted behavior were retained. |
| P4.2 | DEFERRED | Measured 55, 1,275, 5,050, 31,375, 125,250 and 500,500 method entries at 10, 50, 100, 250, 500 and 1,000 classes. The 1,000-class parse used 42 MiB and had 0 diagnostics. A shared-table design needs tests for linking order, overrides, private members and variance before adoption. |
| P4.3 | DEFERRED | Existing cyclic CFG and heap-domain benchmark converged on 256 blocks, about 7.5 ms per ten iterations. The large-state-space and alternate-domain join experiments remain open. |
| P5.1 | INCONCLUSIVE | The 128 KiB streaming case had 191 ms syntax and 291 ms budgeted medians in separate runs. This includes checkpoints, token charging and AST observation. Their individual costs were not isolated. |
| P5.2 | DEFERRED | Streaming lex timing brackets generator advancement per token. Inlining only the elapsed-time arithmetic kept the same clock reads and gave 186 vs 188 ms parse-only in one seven-sample streaming run. Retain the existing timing code. |
| P5.3 | ACCEPTED | Reused one parser with caching over 512 inputs and periodic errors and cancellations. Live PHP heap was 2,506,752 / 2,507,184 / 2,507,400 bytes after 1,000 / 10,000 / 100,000 successful parses. Allocated heap stayed at 4 MiB, RSS at approximately 19 MiB and GC reported no cycles collected. |

### Reproduction and correctness

For manual sweeps, pass a PHP file to the existing benchmark so its
directory size filter does not remove threshold and large-source
inputs. The following creates the CRLF simple and braced workloads.
Use each input with the same target configuration in separate baseline
and candidate checkouts.

```bash
mkdir -p build/perf/inputs
python3 - <<'PY'
from pathlib import Path

root = Path('build/perf/inputs')
for name, unit in [('simple', b'$a '), ('braced', b'{$a} ')]:
    for n in [100, 500, 1000, 2000, 4000, 8000, 16000, 32000]:
        for layout, separator in [('single', b''), ('crlf', b'\r\n')]:
            source = b'<?php $s = "' + (unit + separator) * n + b'";'
            (root / f'{name}-{layout}-{n}.php').write_bytes(source)
PY
taskset -c 0 php -d opcache.enable_cli=0 tools/quality/parser-benchmark.php \
    kariricode build/perf/inputs/simple-crlf-32000.php 30
```

For heredoc, use `<?php $s = <<<DOC\n`, repeat `    {$v}\n` and close
with `    DOC;`. For the same-line comment case, repeat `/* x */`
8,000 times between `<?php ` and `echo 1;`. To reproduce the exact
token lanes, write the opening tag, 16,381/16,382/16,383 semicolons
and EOF. See `performance-corpus.json` and §5.11 for the frozen real
corpora. For the native instruction gate, use the 1/2-pass difference
in `performance-gate.py` and the frozen own (308 files), nikic (268)
and Symfony (360) inputs from the performance workflow.

The focused regression tests exercise UTF-8 byte positions, CRLF,
checkpoint crossings, backward lookups, nested and escaped interpolation,
heredoc indentation after braced expressions, native comment columns,
and replay after early lexical failure. A baseline/candidate comparison
also matched serialized ASTs and ordered diagnostic records for seven
generated inputs, with and without a resource budget. The source,
nikic and Symfony corpora had zero node-count mismatches, zero
interpolation-part differences and zero oracle-accepted files rejected
by KaririCode. Round trips passed on 310, 268 and 360 files respectively.
Two isolated fuzz seeds passed 105 cases each. Recovery detected all
245 invalid mutants and reported no crash or timeout.

### Integrated comparison and instruction lock

The nikic package corpus contains 268 files and 515,426 bytes. Every
measured pass below accepted all files. Each sample covers the entire
corpus once.
The figures are from the reversed-order round of 30 measured passes
after two warm-ups per process, pinned to one CPU. Cells show nearest-rank
P50 / P95 / P99 in milliseconds. First-round medians varied substantially
under host throttling, and the direction changed in multiple lanes.
Wall time supplies a comparison for this machine. Use the instruction
counts below for the same-host main/candidate regression check.

| Host | Mode | Main | Candidate | nikic | Candidate MiB/s | Candidate heap / RSS MiB |
|---|---|---:|---:|---:|---:|---:|
| 8.4.28 | plain | 69.9 / 99.2 / 122.4 | 68.5 / 73.1 / 75.4 | 84.6 / 111.5 / 113.4 | 7.18 | 10.0 / 26.0 |
| 8.4.28 | opcache | 58.3 / 60.8 / 62.3 | 59.3 / 65.4 / 65.7 | 77.4 / 94.0 / 120.5 | 8.29 | 8.0 / 29.1 |
| 8.4.28 | jit | 56.3 / 58.8 / 59.4 | 56.7 / 62.4 / 77.7 | 49.4 / 57.2 / 59.3 | 8.68 | 10.0 / 33.4 |
| 8.5.13 | plain | 64.9 / 91.5 / 96.4 | 102.5 / 139.1 / 166.3 | 115.2 / 152.9 / 160.0 | 4.80 | 10.0 / 26.8 |
| 8.5.13 | opcache | 59.5 / 64.1 / 87.1 | 60.6 / 69.4 / 78.6 | 75.3 / 81.3 / 105.3 | 8.12 | 8.0 / 30.1 |
| 8.5.13 | jit | 56.8 / 96.0 / 111.1 | 79.4 / 104.5 / 156.4 | 51.7 / 68.6 / 85.2 | 6.19 | 10.0 / 34.3 |
| 8.6.0 | plain | 66.6 / 102.6 / 102.7 | 64.7 / 84.2 / 93.2 | 82.4 / 91.1 / 110.3 | 7.60 | 10.0 / 27.1 |
| 8.6.0 | opcache | 57.5 / 74.6 / 79.4 | 57.9 / 59.8 / 73.9 | 76.5 / 101.9 / 109.6 | 8.49 | 8.0 / 30.5 |
| 8.6.0 | jit | 57.2 / 116.1 / 157.6 | 53.6 / 57.7 / 67.0 | 48.4 / 58.1 / 67.8 | 9.17 | 10.0 / 34.9 |


Two additional reversed-order PHP 8.5.13 runs narrowed the medians to
67.60–69.84 ms on main and 65.96–68.48 ms on the candidate in plain CLI,
and 58.20–58.60 ms on main and 56.21–56.90 ms on the candidate with
tracing. The large differences between the earlier 8.5.13 rounds
did not recur.

On the integrated PHP 8.4.28 build, the 32,000-part CRLF simple
input measured 1,221 → 249 ms median and the braced input measured
2,617 → 458 ms median. Both peaked at 46 MiB of allocated PHP heap and about 64 MiB RSS,
with matching serialized trees. The 16,000 to
32,000 doubling gave growth exponents of 1.76 → 1.08 for simple
and 1.84 → 1.08 for braced interpolation.

Additional 8.4.28 lanes used the frozen repository and Symfony inputs.
Each row reports the median of 15 warmed passes, in milliseconds.

| Corpus | Mode | Main | Candidate | nikic |
|---|---|---:|---:|---:|
| own | plain | 187.7 | 182.8 | 242.9 |
| own | jit | 154.1 | 154.9 | 137.7 |
| symfony | plain | 240.7 | 246.3 | 302.4 |
| symfony | jit | 206.6 | 203.2 | 181.4 |

The native php-ast 1.1.4 extension accepted the same 268 package files
on PHP 8.4.28 with AST version 120. It measured 7.36 / 7.85 / 8.64 ms
(P50 / P95 / P99), 6.0 MiB allocated PHP heap and 21.0 MiB RSS.
This is a native syntax-tree reference with different tree and
diagnostic coverage. Mago measurements remain maintainer-run per
`docs/quality/mago.md`.

Cachegrind, PHP 8.4.28, OPcache without JIT, frozen corpus paths and
the existing 1/2-pass protocol. The file digests match the lock.

| Corpus | Corpus SHA-256 | Main instructions | Candidate instructions | nikic instructions | Change |
|---|---|---:|---:|---:|---:|
| own | `95cf8d0a6cb102b0847a0f1aa40e63464edbff5d82c144aa76d07bbdd05030a9` | 1,383,609,441 | 1,385,600,554 | 1,943,247,519 | +0.14% |
| nikic | `e78729d4bc5231c85c0a65f72529b6701b0f337aeeac7166c2efd64207759bce` | 501,346,383 | 501,891,336 | 712,273,812 | +0.11% |
| symfony | `176f84da732ae06dff97707ab8a64b3b7b618b4af1225d9951e3217563db624d` | 1,852,050,662 | 1,853,165,191 | 2,637,476,991 | +0.06% |

Both main and the candidate exceed the checked-in ratio limits on this
PHP 8.4.28 Debian build and on PHP 8.4.27. The checked-in patch version matches. Instruction counts vary
with the PHP build and host environment.
The lock and threshold were preserved. See the Ubuntu acceptance follow-up below.

### Zend profile and scope

With the tracing JIT active on PHP 8.4.27, Callgrind's warm-up plus one
pass less warm-up alone gave 370.73 M instructions for KaririCode
and 398.90 M for nikic. Anonymous executable regions attributed to
compiled traces accounted for approximately 78.74 M and 139.76 M
instructions. Rows below report steady-pass calls and exclusive
instruction costs, counted independently. Recursive inclusive costs
overlap and are excluded from the totals.

| Helper | KaririCode calls / exclusive instructions | nikic calls / exclusive instructions |
|---|---:|---:|
| `execute_ex` | 54,587 / 14.71 M | 69,203 / 9.72 M |
| `zend_check_user_type_slow` | 396,673 / 15.33 M | 40,829 / 1.65 M |
| `zend_verify_property_type` | 381,363 / 7.83 M | 245,611 / 4.59 M |
| `zend_objects_new` | 168,997 / 5.55 M | 142,909 / 4.76 M |
| `zend_objects_clone_members` | 36,186 / 4.53 M | 0 / 0 |
| `zend_hash_find` | 126,359 / 3.50 M | 48,106 / 1.26 M |
| `zend_hash_index_find` | 29,049 / 0.45 M | 219,977 / 3.74 M |

On PHP 8.4.28, 8.5.13 and 8.6.0, KaririCode's tracing logs recorded
242, 234 and 225 aborts attributed to too many side exits on the
nikic corpus. The 8.4 trace-start log identified failures in
`ExpressionParser::parseAssignment()`, `PhpParser::parseProgram()`
and a side trace in `dispatchStatement()`. The helper counts alone
cannot apportion those exits across type guards, enum lookup and
other opcode paths. Comparable class-constant handler counts remain unavailable. The kernel returned EPERM for
hardware performance counters, leaving cycles and hardware IPC
unmeasured. Cache and branch figures in this section are simulated.

An Xdebug constructor trace over 80 echo statements counted
Token/Span/Position PHP constructor calls of 1/1/2 for native
indexed parsing, 403/564/806 for custom indexed and streaming,
and 403/566/808 for budgeted streaming. Injecting a lexical error
gave 407/570/818. An 80-fragment input gave 1,202/1,361/2,642.
These counts cover executed constructors. Clone counts and deferred
span work are reported separately. A valid 4 MiB repeated-echo
input parsed with a 4.34 s median and a 508 MiB allocated PHP heap
on PHP 8.4.27. Size and shape coverage remain selective across the
workloads. The full cross-product of sizes, target versions,
engines, profilers and parse options remains open.

The final 8.4.27 suite completed 3,558 tests with 162,407 assertions
and 23 skips, and 8.5.13 completed with the same counts. PHP 8.6.0
completed 3,558 tests with 158,663 assertions, 45 skips and the
existing integer-conversion notice in `DefaultValueTest`, independently
reproduced on main. The conformance suite completed 67 tests.
The PHP 8.6 conformance oracle had zero mismatches on 966 cases, and the
inheritance oracle matched Zend on 469 sources. PHPStan, Psalm,
complexity and style passed using sequential modes where socket
creation blocked parallel workers. The initial changed-line mutation run generated 99 mutants, skipped
four and killed 87 of the 95 evaluated, for 91.58% MSI and covered-code
MSI. The later full and changed-line runs are recorded below.

### Acceptance follow-up

The seven commits were consolidated as `c3677c7`. A Git tree comparison
verified that the resulting source, tests and catalogue are identical
to the original series. The experiments below use disposable variants.
The baseline file and its 1% tolerance are unchanged.

**ADR-021.** The previous measurements used Debian PHP builds. The
[official main job](https://github.com/KaririCode-PHP/parser/actions/runs/47907581665/job/146936104743)
passed at `87c9d353` with PHP 8.4.28 and Ubuntu Valgrind
`1:3.22.0-0ubuntu3`. A read-only Ubuntu 24.04 container reproduced
that result on the same development host using the matching
Ubuntu php-builder CLI, Valgrind 3.22.0, and glibc
`2.39-0ubuntu8.12`. The frozen digests and the existing warm-up/one-pass
subtraction were verified by the gate. The controlled nikic-corpus crossover isolated the difference to the
PHP and OPcache build. Ubuntu PHP gave 0.693590 on Debian, while Debian
PHP gave 0.703953 on Ubuntu with the same Valgrind 3.22 and system
libraries as the Ubuntu control. Switching the Ubuntu control from
Valgrind 3.22 to 3.24 moved 0.693683 to 0.693682. Both matched hosts
used PHP 8.4.28. Compiler settings and the PHP and OPcache binaries remain grouped in this experiment.

| Corpus | Official main | Ubuntu reproduction, main | Ubuntu reproduction, candidate | Locked limit |
|---|---:|---:|---:|---:|
| nikic | 0.693668 | 0.693683 | 0.694436 | 0.700573 |
| Symfony | 0.692246 | 0.691523 | 0.691940 | 0.698783 |
| Own | 0.701935 | 0.701863 | 0.702859 | 0.708883 |

All three lanes passed for both revisions in the Ubuntu reproduction.
For the nikic corpus, Ubuntu counted 521.69 M KaririCode and 752.05 M
nikic instructions on main. Debian counted 501.35 M and 712.27 M
under the same harness. Moving from Ubuntu to Debian reduced the
numerator by 3.9% and the denominator by 5.3%, increasing the ratio.


**The 4 MiB parse.** The repeated-echo fixture contains 246,723
statements and 1,233,617 lexer tokens including EOF. An isolated
PHP 8.4.27 parse peaked at 504 MiB allocated heap, with a peak of
494.08 MiB in live PHP allocations. The earlier repeated benchmark measured
508 MiB allocated heap. A separate post-parse traversal and shallow
allocation calibration attributed the following live object costs.
The counting traversal's own memory is excluded from the parse peak.

| Retained object category | Objects | Estimated shallow live MiB |
|---|---:|---:|
| AST nodes | 986,893 | 105.4 |
| Spans | 986,893 | 150.6 |
| Positions | 1,480,338 | 135.5 |

The remaining live heap includes arrays, lexemes, Zend object-store
bookkeeping, loaded classes and the 4 MiB source. Instrumented constructor
counts were 1,233,618 tokens, 1,727,065 spans and 2,467,236 positions.
About 740,000 spans and 987,000 positions thus contribute allocation
traffic without appearing in the retained AST. The cursor buffered
at most three tokens. A lexer-only pass peaked at 8.0 MiB allocated
heap, including source and startup. Separate calibrations put one-entry
list arrays at 216 bytes and six-byte variable lexemes at 40 bytes.
One of each per statement explains approximately 50.8 MiB for the
echo expression lists and 9.4 MiB for the variable names. The
statement list and Zend bookkeeping account for further residual heap.
After releasing the AST and collecting cycles, 34.2 MiB of live
heap remained, which includes loaded classes and object-store storage.

Dropping the caller's source reference left the source reachable
through the parser-owned lexer. Dropping the parser and collecting
its cycle reduced live heap by 4.04 MiB while the AST stayed live.
A scratch lexer cleared its source on generator teardown and freed
4.00 MiB at the caller's `unset` without changing the peak. This
addresses retention in a reused parser. Reducing peak requires a
different representation for the retained AST metadata.

**Indexed token boundary.** The 16,384/16,385 cases are adjacent
semicolon files under the byte cap, each counting the open tag and EOF.
At 16,385 tokens, the ordinary parse took 51–52 ms P50 in two
reversed-order rounds. Forced streaming on the same bytes measured
45–54 ms, and admitting the already projected columns in a scratch
build took 12 ms. Standalone native tokenization plus projection took
about 1.2 ms. The growth comes predominantly from streaming lexing,
eager allocation and cursor/parser work, while rejected indexed
work accounts for a small separate cost. All three parse routes
produced matching serialized AST digests for the same input. The
cap remains in place. The steady-pass Cachegrind dissection on those
same bytes counted 431.78 M instructions for normal fallback, 413.91 M
for forced streaming, and 130.06 M for admitted columns. Rejected work
added 17.87 M instructions. Streaming added 283.85 M relative to
admitted columns. A separate standalone projection pass counted
19.47 M. The streaming difference includes cursor, lexer, allocation
and parser costs. Timing brackets around 16,385 calls that construct
a token with its span and positions totaled 18.62 ms at the median in
a throttled run. That combined time includes clock calls and
instrumentation.

**Inheritance.** The methods-only overlay stores local definitions
and a parent reference. An effective view uses child-first order and
keeps the original treatment of partial materialization when an
override fails. The scratch implementation agreed with Zend on all
469 PHP 8.6 inheritance fixtures. At 1,000 classes, the allocated
peak fell from 42 to 18 MiB, while median type checking rose from
138 to 188 ms. The overlay rebuilds effective views during early
binding, inheritance and abstract-member checks. It was withheld
because it trades away link throughput, and the test covers only
method sharing. Properties, constants and mixed hierarchies need
separate evidence.

**Resource budgets.** On the 128 KiB streaming fixture, the instrumented
production path made 146,726 checkpoints, 46,256 observations, 77,091
WeakMap lookups, 46,254 hits and 30,837 inserts. A separate 50,000-call
calibration with JIT disabled measured minimum/median nanoseconds of
38/40 for a plain checkpoint, 92/176 with a deadline, and 69/149
with a cancellation callback. A hot WeakMap read was 14/17 ns and
an insert was 43/124 ns. Cached observation measured 116/123 ns
and first-time leaf observation 274/293 ns. These timings overlap
by construction, and their spread reflects concurrent work on the
two-CPU quota. The actual budgeted parse also ran under Xdebug.
Exclusive shares of the instrumented run were 8.16% for
`depth()`, 7.29% for `observe()` and 1.66% for `checkpoint()`.
The profiler and direct instrumentation returned the same call
counts. The budget contract and call order remain intact.

**JIT native edges.** The Zend perf map maps generated code
addresses to PHP trace roots. A PHP 8.4.28 tracing Callgrind run over the
nikic package corpus, subtracting startup plus warm-up from startup
plus warm-up and one pass, counted 371.57 M steady instructions.
In the same difference, `ExpressionParser::parseMemberAccess()`
(line 1690) made 33,747 calls to one of the native class-type-check
paths, `TokenCursor::consumeSpan()` (line 404) made 27,080, and
`PhpParser::parseMethod()` (line 1825) made 20,524. The second
type-check path received 26,975 from `consumeSpan()`, 21,513 from
`parseMemberAccess()`, and 18,691 from
`ExpressionParser::plainString()` (line 757).

Direct native hash-find edges included `NativeTokenStream::project()`
(line 194, 17,084 edges), `consumeSpan()` (10,208) and
`parseMemberAccess()` (8,440). Edges into a native object-initialization
handler included `parseMemberAccess()` (5,509), `plainString()`
(4,296) and `consumeSpan()` (3,318). The native clone handler was
reached from `consumeSpan()` (6,268), `parseMemberAccess()` (5,050)
and `TokenCursor::join()` (line 619, 4,346). These source lines
name the trace roots, including any inlined calls inside the trace.
Native interpreter and allocation paths outside mapped traces
retain their native labels in the evidence.

An independent PHP clone tally gave 34,675 clones at
`Span::over()` and 1,511 at `Node::withAttribute()` per pass,
reconciling exactly to the native count of 36,186. The trace abort
log also identifies `ExpressionParser::parse()` around lines
288, 296 and 310 among the roots that exhausted side exits.
Type declarations and contracts remain intact.

**Full mutation acceptance.** The
[official ten-shard run](https://github.com/KaririCode-PHP/parser/actions/runs/48116855234)
passed on `567b0b2170823173c6fecb643b8bded8ecad2e00`. It generated
19,848 mutants and counted 18,350 test kills, 1,181 escapes and zero
uncovered mutants. The aggregate recorded 94.01% MSI, 93.77% strict MSI
and 100% mutation coverage. The strict result and runtime guard passed
with a 404.52-second critical shard and 2,954.52 total worker-seconds.
The local monolithic run exited with status 255 after hitting its
1 GiB PHP memory limit and produced no final score.

Commit `271d058` added relative-position checkpoint tests while keeping
the full-run source tree. The
[PR changed-line mutation run](https://github.com/KaririCode-PHP/parser/actions/runs/48120297264)
passed on that revision with 89 kills, 93.81% MSI and 91.75% strict MSI.
The previous PR run had reported 89.69% strict MSI.

## 5.16 Tracing JIT crossover (2026-12-08)

On the nikic corpus at `271d058`, the crossover reproduced on three
PHP builds. Each cell is the median of three pinned process medians,
with two warm-up passes and 15 measured passes per process. The order
of engines was reversed in the second round on all three builds.
The order of modes was also reversed on PHP 8.4.28. Both engines
accepted all 268 files in the same corpus.

| PHP | KaririCode OPcache | KaririCode tracing | nikic OPcache | nikic tracing |
|---|---:|---:|---:|---:|
| 8.4.28 | 59.72 ms | 58.54 ms | 77.37 ms | 51.21 ms |
| 8.5.13 | 60.06 ms | 56.22 ms | 77.13 ms | 48.48 ms |
| 8.6.0 | 58.94 ms | 56.49 ms | 75.87 ms | 50.95 ms |

On PHP 8.4.28, tracing reduced KaririCode latency by 2.0% and nikic
latency by 33.8%. In function JIT mode, the medians were 62.17 ms
and 79.88 ms respectively. With 40 warm-up passes and 30 measured
passes, tracing still favored nikic (59.74 versus 50.21 ms).

The counter-budget trial set `opcache.jit_max_exit_counters=32768`,
`opcache.jit_max_side_traces=512`, and
`opcache.jit_max_root_traces=4096`. In diagnostic runs with
`opcache.jit_debug=0x3b000`, it eliminated all 261 recorded
KaririCode aborts for too many side exits. The median with two
warm-up passes rose from 58.54 to 62.49 ms. With 40 warm-up passes,
the larger-budget trial gave 57.12 and 57.15 ms, versus
56.48 and 56.80 ms in two reversed-order control rounds. The
extra compilation capacity did not produce a sustained gain.

The new trace logs localize exits to the Pratt operand switch
(`ExpressionParser::parse()`, line 254) and the subsequent
expression paths (including lines 288 and 310). Two scratch
variants changed only that switch: an explicit `isset` lookup,
and a complete operand table with a default entry for every token
kind, initialized once per parser. All corpus acceptance digests
matched. The paired tracing latency changes were −5.45%, +5.13%,
−3.86% for the first and −1.06%, +6.27%, −1.49% for the second.
Neither variant gave a repeatable tracing improvement.

The earlier paired native profiles in §5.14 and the trace-root
mapping in §5.15 explain where to investigate next. KaririCode
executes fewer total instructions, with a smaller share inside
compiled traces. The mapped cursor span and Pratt member-access
paths reach native helpers for class checks, object construction and
cloning. These costs and the simulated instruction-cache misses
describe the observed difference. The experiments leave their
individual contributions to elapsed time unresolved. The shortfall
persists after extra warm-up and after removing the trace-counter
aborts. No production candidate was adopted in this follow-up.

## 5.17 Independent third-order investigation and closure (2026-12-08)

An independent adversarial audit starting from `351cb69` (Ubuntu 24.04 container with
`shivammathur/php-builder` PHP 8.4.28 + `php_8.4-dbgsym`, 8.5.13, 8.6.0, Valgrind
3.22.0 and glibc `2.39-0ubuntu8.12`, pinned CPU 0 via `taskset -c 0`) verified the
baseline, identified overlooked algorithmic and runtime bottlenecks across P0–P6, and
completed an engineering closure review covering diagnostic/budget parity, exhaustive
packed-span and lexer verification, semantic equivalence, per-commit attribution, and
full-lifecycle memory reconciliation.

### Findings, closure verification, and classifications

| Area | Hypothesis / Finding | Closure Verification | Production Action |
|---|---|---|---|
| **P0.1** | `NativeTokenStream::rekeyed()` `O(C × D)` comment remapping reachable via adjacent name merges (`/*c*/a\ `) | **CONFIRMED** (`4,033.7 ms` at N=7,500, exp `1.99`); `0` diffs against `PhpLexer` on dense-comment name runs | **ACCEPTED** — in-place row merge (`array_pop` + append); deleted `$dropped` & `rekeyed()` (`4,033.7 → 15.96 ms`, **253×**) |
| **P0.2** | `StringInterpolation::braced()` `O(N²)` suffix rescanning on malformed/unclosed interpolations | **CONFIRMED** (exp `1.93–2.05`), **BLOCKED ON EQUIVALENCE**: differential testing of `cannotCloseBraced()`/`markUnclosed()` showed `21/23` plain, `21/23` budget (`maxTokens=25`), and `2/2` direct diffs — skipping fragment lexing silently dropped lexical diagnostics (`9501`, `9503`, `9504`), altered truncation/cascade ordering, and reduced `ResourceBudget` token charges (`54 → 6`), changing `maxTokens` aborts and resulting ASTs. Preserving `Θ(k²)` token charges and per-offset lexical diagnostics cannot be achieved in `o(k²)` without a contract-level ADR | **REVERTED / DEFERRED** — `cannotCloseBraced()` and `markUnclosed()` removed; after revert, `0/23` plain, `0/23` budget, `0/23` cancel, and `0/2` direct diffs against `351cb69`. Since then the unbudgeted path is bounded, not made equivalent: see 5.31 |
| **P0.3** | Nested interpolation amplification from byte-by-byte scanning in `PhpLexer` (`skipQuoted`, `stringStep`, `codeStep`, `blockCommentStep`, `scanLineComment`) and unconditional `preg_replace_callback` in `decode()` | **CONFIRMED** (`984.8 ms` at D=40, 32 KiB inner payload); `0/63` structured + `1,000/1,000` randomized baseline-vs-candidate lexer diffs across all 256 byte values, NUL, UTF-8/invalid UTF-8, CR/CRLF/LF, heredoc/nowdoc, fragments, early close, cancellation, and reuse | **ACCEPTED** — unbudgeted `strcspn()`/`substr_count()` bulk runs in `PhpLexer` + `!str_contains($raw, '\\')` fast path in `StringInterpolation::decode()` (`984.8 → 6.74 ms`, **146×**) |
| **P1** | Tracing JIT crossover (`1.121` on 8.4, `1.118` on 8.5, `1.070` on 8.6) caused by low JIT-native share (`21.1%` vs `34.2%`, nikic's single `doParse` super-trace is `25.1%` alone), `9.68×` `zend_check_user_type_slow`, `10.8×` `ZEND_FETCH_CLASS_CONSTANT`, `233K` `ZEND_COALESCE`, `232K` `zend_jit_verify_arg_slow` (union `Span\|int`), and `36.2K` `Span::$blank` property-type writes | **CONFIRMED** (paired PHP 8.4 JIT Callgrind: `387.70 M` KC Ir vs `413.36 M` nikic Ir — KC executes 6.2% fewer Ir yet loses wall-clock due to lower derived Ir/ms from separate Cachegrind and wall-clock runs; hardware PMU IPC counters were not measured) | **ACCEPTED** — removed `Span::$blank`, narrowed 11 infix methods from `Span\|int` to concrete `Span` + `Span::merge()`, folded hot constants, replaced `??`/`?->`/named-arg `in_array()` with `isset()`/`if`/direct checks, inlined `consumeSpan()`, empty-args fast path |
| **P1.6** | Ubuntu `php-builder` vs Debian build sensitivity | **CONFIRMED** (`-mno-omit-leaf-frame-pointer` adds leaf prologues hitting nikic's higher leaf-helper count `-5.3%` vs KC `-3.9%`) | **DEFERRED** (environmental/toolchain property; baseline untouched) |
| **P2.1** | Retained AST memory amplification on streaming parses (`494.05 MiB` live on SPEC-004 4 MiB fixture; `405.66 MiB` live on 13-byte echo fixture) | **CONFIRMED**; `120,000` randomized coordinate/merge cases + `1,584` cross-representation matrix pairs (`Position`, `SourceLines`, packed, materialized, serialized) + UTF-8/CRLF/overflow/32-bit guard passed with `0` failures. Trade-off quantified: full 100% AST `Position` materialization adds `+39.31 MiB` on `spec004_4mib` (unshared `Position`s on merged packed spans) and `+1.72 MiB` on `nikic` `start`-only reads (`-1.17 MiB` when both ends are read) | **ACCEPTED** — 5-prop `Span` (128 B Zend bin, `-32 B/Span`) + 63-bit packed `(startLine, startCol, deltaLine, endCol)` in `Span::$lines`: SPEC-004 4 MiB live `494.05 → 342.56 MiB` (**-151.49 MiB / -30.7%**, alloc peak `506.01 → 350.01 MiB`); 13-byte 4 MiB live `405.66 → 271.54 MiB` (**-33.1%**) |
| **P2.2** | `PhpLexer::$source` pins full input string after parse until parser release | **CONFIRMED** (`4.01 MiB` retained after caller `unset($source)`); verified retained streaming ASTs stay valid across subsequent parses and GC | **ACCEPTED** — clear `$source`/`$bag`/`$comments`/`$checkpointSpan` in `tokens()` & `fragment()` `finally` blocks (`342.56 → 338.55 MiB` immediately at `unset($source)`) |
| **P2.5** | `LiteralRules::indentation()` allocates full line array via `explode("\n", substr(...))` | **CONFIRMED** (`97.44 ms`, `+10.43 MiB` peak delta on 4 MiB heredoc) | **ACCEPTED** — in-place `strpos()`/`strspn()` scan (`97.44 → 32.56 ms`, peak delta `10.43 → 0.07 MiB`, **149×** less peak alloc) |
| **P3** | Indexed-to-streaming performance cliff (`16,384 → 16,385` tokens: `3.88×`, `code_1mib`: `2,841 ms` / `201.7 MiB`) | **CONFIRMED** (`window` mode: `maxBufferedTokens = 1`, `allocatedPeakDeltaBytes = 0`; `parse` 50K stmts: `103.1 MiB` peak) | **ACCEPTED** (mitigated without weakening streaming memory guarantees via packed `Span`, bulk `PhpLexer` scanning, and single-byte delimiter fast path). Raising indexed caps or prefetching tokens **REJECTED** |
| **P4.1** | Deep inheritance linking wasted `O(parent)` scans in `CompileTimeLinker` & `Inheritance` | **CONFIRMED** (`302.2 ms` at 1,000 classes); `0/321` baseline-vs-candidate and `0/321` Zend PHP 8.4/8.5/8.6 oracle diffs across `107` mixed hierarchies (3-level abstract chains, promoted `#[\Override]`, hooks, private members, typed constants, variance, anonymous classes, diagnostic precedence) + `469/469` repository Zend oracle | **ACCEPTED** — `O(1)` 0/1-member `canEarlyBind()`/`members()`, skip `methodOverride`/`propertyOverride` when `$overrides` is null, propagate `$abstract`, restrict `hooked()` to own property keys (`302.2 → 89.2 ms`, **3.39×**) |
| **P4.2** | `ClassShape::isSubtypeOf()` recursive `strtolower()` per level & `Variance::specialSubtype()` 3-closure allocation per call | **CONFIRMED**; covered by the 321-case Zend 8.4/8.5/8.6 oracle matrix | **ACCEPTED** — iterative pointer/interface walk + bitmask guard without closures (`24.0 ms` linear at 400 classes) |
| **P4.3** | `EscapeState::mayEscape()` `O(K²)` (`escapedRegions()` + `ksort()`) and `DataFlowWorklist::take()` LIFO `array_pop()` sequential-diamond blowup | **CONFIRMED** (`79.9 ms` at K=400; `21.1 ms` at D=14 diamonds); `EscapeState`: `0/53,630` mismatches across `2,000` randomized directed graphs (+ saturation); `DataFlowWorklist`: `0/8` LIFO-vs-FIFO diffs across `PhpTypeTransfer` & `PhpHeapTransfer` (cyclic, nested loops, diamonds, aliases, heap escapes, `try/catch/finally`, reversed successor orders, zero partial leaks on low `maxSteps`, clean cancellation) | **ACCEPTED** — early-exit key DFS in `mayEscape()` (`79.9 → 14.8 ms`, **5.4×**) + FIFO head-index queue in `DataFlowWorklist` (`21.1 → 2.1 ms` at D=14, **10.1×**; note: FIFO eliminates sequential-diamond exponential blowup but does not guarantee linear complexity for arbitrary cyclic CFGs) |
| **P5** | `ResourceBudget` checkpoint/observation overhead | **CONFIRMED** (`BudgetAccountingContractTest` `48/48` tests, `144` assertions preserved exact) | **DEFERRED** — exact checkpoint counts preserved unmodified |
| **P6** | Shared-process JIT cross-contamination & lazy-vs-eager position parity | **CONFIRMED** (single engine per process required) | Documented in benchmark protocol |

### Paired JIT Callgrind native helper attribution (PHP 8.4.28, baseline `351cb69`, nikic corpus)

Steady-pass difference (`1 pass − 0 pass`, warm-up included, `--cache-sim=no --branch-sim=no`):
KaririCode `387,695,434 Ir` (`21.10%` in JIT native code, `589` root / `449` side traces, `259` `too many side exits`, `252` `trace blacklisted`);
nikic `413,358,968 Ir` (`34.20%` in JIT native code, `25.10%` in one `doParse` loop trace, `0` `too many side exits`, `35` `trace blacklisted`).

| Native helper | KaririCode calls / excl. Ir | nikic calls / excl. Ir | Ratio (calls) |
|---|---:|---:|---:|
| `zend_std_write_property` | 154,209 / 18.39 M | 139,343 / 15.77 M | 1.11× |
| `zend_check_user_type_slow` | 395,064 / 16.45 M | 40,829 / 1.77 M | 9.68× |
| `execute_ex` | 50,672 / 14.49 M | 69,203 / 9.72 M | 0.73× |
| `zend_jit_assign_to_typed_prop` | 131,542 / 9.54 M | — | — |
| `zend_verify_property_type` | 382,644 / 9.00 M | 245,611 / 5.33 M | 1.56× |
| `zend_jit_verify_arg_slow` | 232,313 / 6.74 M | — | — |
| `zend_objects_new` | 169,032 / 5.72 M | 142,909 / 4.91 M | 1.18× |
| `ZEND_FETCH_CLASS_CONSTANT` | 179,447 / 5.62 M | 16,604 / 0.49 M | 10.81× |
| `zend_objects_clone_members` | 36,186 / 4.60 M | 0 / 0 | ∞ |
| `zend_hash_find` | 125,843 / 4.16 M | 48,104 / 1.52 M | 2.62× |
| `ZEND_COALESCE_SPEC_TMP_HANDLER` | 232,999 / 4.17 M | 354,692 / 6.53 M | 0.66× |
| `zend_jit_trace_exit` | 14,854 / 4.02 M | — | — |
| `zend_hash_index_find` | 29,135 / 0.45 M | 219,977 / 3.74 M | 0.13× |

### Per-commit attribution and integrated candidate (closure build)

Isolated clones on `351cb69` (Ubuntu 24.04, `taskset -c 0`, 3 interleaved reversed rounds × 15 warmed passes on `vendor/nikic/php-parser/lib`, ADR-021 steady Cachegrind Ir on PHP 8.4.28, and 4 MiB SPEC-004 fixture `echo $value + 1;\n` × 246,723, `4,194,297` bytes, SHA-256 `eadf200b47540396`):

| Lane / Metric | nikic | Baseline (`351cb69`) | Commit 1 (`NativeTokenStream` + `decode`) | Commit 2 (runtime / `Span` / JIT) | Commit 3 (semantic) | Integrated closure |
|---|---:|---:|---:|---:|---:|---:|
| PHP 8.4.28 plain (ms / ratio) | 180.88 | 156.83 (0.8670) | 157.57 (0.8712) | 159.70 (0.8829) | 157.44 (0.8704) | **159.91 (0.8841)** |
| PHP 8.4.28 opcache (ms / ratio) | 166.57 | 146.01 (0.8766) | 144.58 (0.8680) | 144.83 (0.8695) | 142.28 (0.8541) | **144.19 (0.8656)** |
| PHP 8.4.28 tracing JIT (ms / ratio) | 111.91 | 125.49 (1.1213) | 124.72 (1.1145) | 122.37 (1.0934) | 124.01 (1.1080) | **122.91 (1.0983)** |
| PHP 8.5.13 plain (ms / ratio) | 175.56 | 156.28 (0.8902) | 156.58 (0.8919) | 159.06 (0.9060) | 156.41 (0.8909) | **160.58 (0.9147)** |
| PHP 8.5.13 opcache (ms / ratio) | 165.48 | 141.88 (0.8574) | 139.92 (0.8456) | 145.14 (0.8771) | 142.12 (0.8589) | **144.26 (0.8718)** |
| PHP 8.5.13 tracing JIT (ms / ratio) | 102.64 | 114.74 (1.1179) | 115.90 (1.1292) | 108.84 (1.0605) | 114.99 (1.1204) | **107.57 (1.0481)** |
| PHP 8.6.0 plain (ms / ratio) | 170.84 | 154.89 (0.9066) | 154.00 (0.9014) | 158.32 (0.9267) | 155.65 (0.9111) | **157.66 (0.9228)** |
| PHP 8.6.0 opcache (ms / ratio) | 160.17 | 139.02 (0.8680) | 137.45 (0.8581) | 139.34 (0.8699) | 136.95 (0.8550) | **139.12 (0.8686)** |
| PHP 8.6.0 tracing JIT (ms / ratio) | 105.38 | 112.74 (1.0699) | 112.02 (1.0631) | 104.74 (0.9940) | 109.47 (1.0389) | **106.29 (1.0087)** |
| Cachegrind steady Ir (`nikic`) | 752.08 M | 522.20 M | 522.41 M (`+0.21 M`) | 518.58 M (`-3.62 M`) | 522.20 M (`+0.00 M`) | **518.84 M (`-3.35 M`)** |
| 4 MiB SPEC-004 parse (ms / live / alloc pk MiB) | — | 8,707 / 494.02 / 504.01 | 8,548 / 494.01 / 504.01 | 8,295 / 342.53 / 350.01 | 8,615 / 494.02 / 504.01 | **8,303 / 342.52 / 350.01** |

File-level ablation of Commit 2 on PHP 8.5 (`plain / opcache / jit`, ms delta vs `base`):
`span_lex` (`+0.16 / -2.54 / -3.24`), `cursor` (`+3.08 / +2.34 / -0.15`), `expr` (`+0.66 / +12.13* / -2.42`, `*` when paired without 5-prop `Span`), `parser` (`+0.48 / +5.43 / -1.92`), combined `c2_all` (`+2.69 / +2.23 / -7.75`). Commit 2 accounts for 100% of the JIT speedup (`-2.3` to `-7.0 pp`), 100% of the Cachegrind Ir reduction (`-3.62 M`), 100% of the AST memory reduction (`-151.5 MiB`), 100% of the 4 MiB streaming throughput gain (`-412 ms`), and the `+1.8–2.2%` plain-PHP / PHP 8.5 OPcache shift (from `isset()` replacing `??` in `TokenCursor`, while PHP 8.4 OPcache improves `-1.82 ms` and PHP 8.6 OPcache stays flat).

### Memory baseline reconciliation and full lifecycle benchmarks (PHP 8.4.28, isolated processes)

The `494.08 MiB` (§5.16) vs `404.08 MiB` (earlier third-order run) live-memory baselines differed solely by statement unit:
- **SPEC-004 fixture (`spec004_4mib`)**: `"echo \$value + 1;\n"` × `246,723` (`4,194,297` bytes, `986,893` AST nodes, `1,233,617` tokens, SHA-256 `eadf200b47540396`) → baseline **`494.05 MiB`** live (`506.01 MiB` alloc peak), candidate **`342.56 MiB`** live (**`-151.49 MiB` / `-30.7%`**, `338.55 MiB` after `unset($source)`, `350.01 MiB` alloc peak).
- **13-byte echo fixture (`thirdorder_4mib`)**: `"echo \$v_001;\n"` × `322,638` (`4,194,300` bytes, `645,277` AST nodes, SHA-256 `f7c8ba6d0305de5e`) → baseline **`405.66 MiB`** live (`416.01 MiB` alloc peak), candidate **`271.54 MiB`** live (**`-134.12 MiB` / `-33.1%`**, `267.54 MiB` after `unset($source)`, `278.01 MiB` alloc peak).

Isolated lifecycle stages (`php -d opcache.enable_cli=0`, `taskset -c 0`, baseline → candidate):

| Fixture | Stage | Parse (ms) | Stage (ms) | Destroy (ms) | Live after parse (MiB) | Stage peak live (MiB) |
|---|---|---:|---:|---:|---:|---:|
| `spec004_4mib` (`986,893` nodes) | `parse` | 8,747 → **8,272** | — | 135.8 → **86.5** | 494.05 → **342.56** | 495.94 → **342.60** |
| `spec004_4mib` | `traverse` | 8,537 → **8,240** | 783 → **682** | 265.8 → **148.3** | 494.05 → **342.56** | 499.95 → **344.45** |
| `spec004_4mib` | `mat_start` / `mat_both` | 8,530 → **8,291** | 959 → 1,917 / 1,045 → 1,992 | 263.2 → **241.3** | 494.05 → **342.56** | 499.95 → 539.26 |
| `spec004_4mib` | `pretty` (`5.67 MB`) | 8,662 → **8,228** | 1,239 → **1,057** | 407.1 → **220.4** | 494.05 → **342.56** | 505.13 → **349.63** |
| `nikic_corpus` (`271` files, `111,788` nodes, SHA-256 `5be4779904061855`) | `parse` | 988 → **875** | — | 16.3 → **12.1** | 53.81 → **40.57** | 53.89 → **40.64** |
| `nikic_corpus` | `traverse` | 949 → **892** | 53.8 → **47.8** | 16.5 → **12.4** | 53.81 → **40.57** | 53.89 → **40.64** |
| `nikic_corpus` | `mat_start` | 962 → **887** | 114.9 → 210.7 | 18.5 → 20.2 | 53.81 → **40.57** | 56.78 → 58.50 |
| `nikic_corpus` | `mat_both` | 976 → **885** | 158.0 → 222.4 | 19.5 → 20.0 | 53.81 → **40.57** | 59.67 → **58.50** |
| `nikic_corpus` | `serialize` + `unserialize` | 971 → **889** | 3,642 → **2,830** | 18.6 → **18.2** | 53.81 → **40.57** | 386.55 → 458.80 |
| `nikic_corpus` | `pretty` (`985 KB`) | 957 → **874** | 154.1 → **144.5** | 16.5 → **12.1** | 53.81 → **40.57** | 54.09 → **40.77** |

### Official ADR-021 instruction gate (final closure candidate)

Ubuntu 24.04, PHP 8.4.28, OPcache enabled, JIT disabled, unchanged `tools/quality/performance-baseline.json` (`tolerance = 0.01`):

| Corpus | Digest | Baseline `351cb69` (this host) | Closure candidate | Locked baseline / limit | Steady Ir delta |
|---|---|---:|---:|---:|---:|
| nikic (268 files, `515 KB`) | `e78729d4bc52` | 0.694332 (`522.20 M`) | **0.689887** (`518.85 M`) | 0.693637 / 0.700573 | `-3.34 M` (`-0.64%`) |
| Symfony (360 files, `1.74 MB`) | `176f84da732a` | 0.692128 (`1,927.78 M`) | **0.685088** (`1,908.18 M`) | 0.691864 / 0.698783 | `-19.60 M` (`-1.02%`) |
| Own (308 files, `1.32 MB`) | `95cf8d0a6cb1` | 0.703083 (`1,442.66 M`) | **0.697355** (`1,430.90 M`) | 0.701864 / 0.708883 | `-11.76 M` (`-0.82%`) |

Verification: PHP 8.4.28 (`3,567` tests / `163,379` assertions, `23` skipped), PHP 8.5.13 (`3,567` / `163,379`, `23` skipped), PHP 8.6.0 (`3,567` / `159,635`, `45` skipped, `1` pre-existing `DefaultValueTest` notice), `composer test-conformance`, `composer validate --strict`, PHPStan (`0` errors), Psalm (`0` errors, `99.9720%` inference), complexity (`2,477` methods, `0` violations), CS check (`0/565`), `BudgetAccountingContractTest` (`48/48`, `144` assertions), `lexer-identity`, `differential` (`src` + `nikic`), `roundtrip` (`src` + `nikic`), `recovery` (`600 2718`), `php86-conformance` (`0` mismatches), `inheritance-oracle check` (`469/469`, `0` diffs), `streaming-memory` (`window`: `maxBufferedTokens=1`, `allocatedPeakDeltaBytes=0`; `parse` 50K: `103.1 MiB` peak), `composer fuzz-isolated` (`210/210`, `0` failures). Changed-line mutation gate (`composer mutation-changed`, Infection `0.35.10`, PCOV, `--git-diff-filter=AMR --git-diff-base=origin/main`): `822` generated, `700` killed, `1` timeout, `70` skipped, `51` escaped, `0` uncovered, `100%` mutation coverage, `93%` covered-code MSI (`+3.22` pp above the required threshold). The full unfiltered sharded gate was not re-executed on the 2-vCPU closure host; `kcode evidence mutation-orchestrator plan --shards 10` produced a valid 10-group plan over `313` sources at this revision, and the unfiltered 10-shard workflow (`mutation-orchestration.yml`) remains the binding integration-milestone gate with unchanged thresholds.


## 5.18 Span lifecycle trade-offs (2026-12-08)

The reference is merge commit `42193b8651bd4ed0712dee44407ee3cf9c46999d`
(PR #191). The isolated experiments used the exact Span source (blob
`3efffba951248e55ecd7748e8e29e4b9424c12a4`) on PHP 8.4.24 NTS Debian
with OPcache available. The supporting Position value object and
SourceLines in the scratch harness were minimal equivalents; this is
not a complete parser checkout. Composer, Valgrind and direct Git
transport were unavailable. The official ADR-021 lock remains unchanged.

**Packed merge candidate.** Both operands of mergePacked have already
passed the field-width validation in pack. Preserve the high start-line
and start-column fields of the selected first endpoint, copy the final
column from the selected last endpoint, and validate only the newly
computed line delta (and integer width). Containment, out-of-range and
negative-delta fallbacks are retained. A 120,000-case mixed-representation
differential and a separate 160,000-case full-width packed-field
differential matched coordinates, merge operand identity and fallback
behavior. The exact candidate blob is `b4b7d7c0ad4b02c95d2242044116b3d99422b4ce`.
The new PHPUnit boundary tests require execution in CI.

The synthetic construction workload creates 30,000 groups of four
spans each: two operand spans, their merged span and an enclosing
statement span, with overlapping coordinates. Seven independently
started processes per variant, runtime and subsequent read mode were
interleaved in randomized order. Each sample constructs 120,000 spans.
The construction medians below pool both read modes (14 samples per cell);
the experiment does not measure complete parsing or steady-state JIT.

| Mode | Baseline construction | Candidate construction |
|---|---:|---:|
| Plain PHP | 39.01 ms | 39.27 ms |
| OPcache, JIT disabled | 33.90 ms | 33.84 ms |
| Tracing JIT | 28.02 ms | 26.24 ms |

The JIT median is 6.4% lower on this isolated workload; ranges overlap.
The plain and OPcache differences are small. Live allocation deltas
after construction are unchanged (21.31 MiB). This candidate remains
subject to full-parser acceptance, not a claimed integrated speedup.

**Rejected transient serialization candidate.** Returning freshly
decoded positions from __serialize without caching them produced the
same serialized SHA-256 for 120,000 synthetic spans (33.43 MiB serialized
data) and 10,000 generated object graphs with repeated references and
pre-materialized endpoints. Nine interleaved plain-PHP process samples
per variant gave 476.97 versus 159.57 ms, peak live heap deltas 124.60
versus 64.75 MiB, and retained deltas after releasing the serialized
string 46.28 versus 21.31 MiB. Both variants used the packed merge
candidate above. These are isolated results.

A counterexample invalidates the optimization: serialize two previously
unmaterialized packed spans, merge them, then serialize the three-span
graph. The reference keeps the first span's start Position and the
second span's end Position in the merged span. The transient variant
leaves both packed, so merge creates new endpoints and loses identity,
including reference identity on round-trip. The two serialized graph
digests differ. A public contract regression test records this sequence.
Do not adopt transient serialization merely because coordinate values
and ordinary serialized bytes match. No serialization change is included
in the production candidate.

**Partial materialization experiment.** A sign-bit scratch variant,
combined with the packed merge candidate, reduced live heap after
start-only reads from 46.28 to 33.29 MiB. It did not improve live heap
after both endpoints were read. Construction results remained variable
and the extra merge guard and identity transitions need further work.
Deferred. No sign-bit change is included in this candidate.

**Remaining work.** Evaluate source-local endpoint sharing without
retaining unbounded source or cache state, an AST cache-specific
serialization design preserving the public wire and alias contracts,
cursor invariants that avoid JIT-sensitive checks, malformed
interpolation recovery with exact diagnostic and budget behavior, and
semantic scalability only when measurements justify the change. Keep
the existing performance thresholds, public contracts and security
controls. The integrated corpus, full lifecycle and official quality
checks are pending for this revision.


## 5.19 Interpolation coordinate locality experiments (2026-12-08)

The exact InterpolationSource blob `84ce0667ecfb68805e8f98b7dcd169a312122dc8`
was reconstructed from the original performance patch and verified against
PR #192. Five scratch candidates attempted to reduce repeated scans within
the existing 1,024-byte checkpoints. None is included in production.

- Last-coordinate cache: reuse the coordinate tuple on an identical query.
- Sequential anchor: resume scanning from the most recent coordinate within
  the current checkpoint.
- Bounded line-range cache: cache the line start through the next LF or
  at most 1,024 additional bytes, without retaining Position objects.
- Look-ahead checkpoint: build one additional block boundary to recognize
  newline-free blocks.
- Locality-gated range: extend the cached range only after observing nearby
  queries on the same line.

Four differential runs each compared two scratch variants against the
reference (480,070 comparisons per run, including a repeated anchor
control). All comparisons matched on absolute and relative coordinates,
empty and newline-dense sources, UTF-8, CRLF, checkpoint boundaries, and
out-of-order queries. Every returned Position remained a fresh object.

The isolated PHP 8.4.24 benchmark used 16,000 input units, 96,000
queries on each of the single-line, CRLF and sparse-line fixtures,
16,001 sequential queries on the newline-dense fixture, and 64,000
random queries on the random fixture. Synthetic locality patterns are
not captured parser traces. The supporting Span was the exact PR #192
candidate; the supporting Position and SourceLines were minimal harness
equivalents. Fixture and query construction are excluded from timings;
index construction and the query loop are included. There was no
explicit warm-up. The comparison used five or seven independently
started process samples per variant, layout and runtime, randomized
within rounds. Tracing JIT activation was verified separately.
All 855 benchmark samples had matching checksums within each
layout/runtime group.

Selected medians for the unconditional bounded line-range candidate
and its own control (milliseconds, seven process samples):

| Layout | Plain baseline / candidate | OPcache baseline / candidate | JIT baseline / candidate |
|---|---:|---:|---:|
| Single line | 39.87 / 25.51 | 36.38 / 26.35 | 26.96 / 19.15 |
| CRLF | 49.47 / 32.61 | 44.54 / 29.27 | 34.62 / 22.78 |
| Sparse lines | 44.99 / 29.77 | 42.43 / 30.09 | 32.72 / 23.76 |
| Dense newlines | 10.56 / 12.96 | 10.60 / 13.11 | 9.15 / 10.17 |
| Random queries | 32.46 / 39.43 | 30.20 / 35.42 | 25.21 / 28.42 |

The locality-gated variant retained gains on single-line and CRLF
queries, but did not eliminate random-query or dense-newline overhead.
The look-ahead checkpoint variant helped newline-free blocks but did not
consistently improve other layouts. The sequential anchor and exact
repeat cache likewise showed inconsistent runtime results.

Decision: defer all five variants. The fixed-size sparse index remains
the production implementation. The bounded range candidate is worth
revisiting only if actual parser traces establish sufficient locality
and end-to-end gains without unacceptable regressions. The next
interpolation investigation should first quantify the cost of the
relative-token-to-absolute-token conversion: the fragment lexer has
already computed relative coordinates, but StringInterpolation::shift
currently resolves absolute positions again by byte offset. A candidate
must preserve lexer diagnostics, cancellation and token accounting,
coordinate identity and serialized object-graph contracts.

No full-parser benchmark or quality gate was run locally in this
experiment; Composer, Valgrind and direct Git transport were unavailable.
No changes were made to the official performance thresholds.


## 5.20 Direct translation of fragment lexer coordinates (2026-12-08)

The interpolation fragment lexer already calculates both relative endpoint
coordinates. The existing shift path resolves the same byte offsets again
through InterpolationSource. A candidate translates the existing line,
column and offset directly against the literal's absolute start, decoding
packed fields without materializing relative Position objects and using
the existing endpoints for non-packed spans. The result remains a
position-built Span with fresh absolute endpoints, preserving the existing
representation and serialization rather than changing it to a lazy span.
The lexical scan, diagnostic emission, token charging, and cancellation
calls are unchanged.

Two scratch variants were compared: packed-only translation with the
existing sparse-index fallback, and translation of both representations.
The former regressed the long single-line tracing-JIT workload, where
many columns exceed the packed limit. The latter removed that fallback
and improved the medians in all twelve synthetic mode/layout cells.
Each variant passed 120,000 coordinate/serialization comparisons,
including 118,492 initially packed cases, mixed cache states, UTF-8,
CRLF, dense newlines and long columns. These are synthetic relative
coordinates, not a completed lexer equivalence run.

The reference Span and InterpolationSource source hashes were verified
against the PR. The harness used minimal equivalent Position and
SourceLines classes. Each timed sample processes 16,000 synthetic
fragment spans derived from 4,000 interpolation-shaped units.
Construction of the byte-coordinate fixtures is outside timing; relative
Span creation, translation and coordinate reads are included. Five
independent processes per variant, runtime and layout were interleaved
in randomized order (180 samples in each experiment). No full-parser
or steady-state JIT speedup is inferred.

Selected medians in milliseconds, baseline / all-representations
candidate (PHP 8.4.24 NTS):

| Layout | Plain | OPcache, no JIT | Tracing JIT |
|---|---:|---:|---:|
| Single line | 22.82 / 16.24 | 22.35 / 16.63 | 21.36 / 18.02 |
| CRLF | 24.45 / 14.37 | 23.44 / 13.84 | 20.70 / 13.67 |
| Sparse lines | 23.61 / 13.92 | 23.21 / 13.42 | 21.00 / 12.36 |
| Dense lines | 25.69 / 13.64 | 24.74 / 13.33 | 23.43 / 12.37 |

The new integration test compares actual fragment lexer spans against
the former offset-index oracle, including budgeted and unbudgeted
lexing, nested literals, heredocs, malformed input, long columns and
newline-heavy sources. This is a blocking correctness test: if any
lexer coordinates disagree, the translation path must be fixed or
withdrawn. Full repository tests, differential diagnostic/budget
checks, representative parsing benchmarks and the unchanged ADR-021
performance gate remain required. The synthetic bench passes the
origin directly rather than timing the real caller's property access.
No full-parser tests were run locally because Composer and direct Git
transport were unavailable. The candidate remains under review.


## 5.21 Endpoint sharing and materialization identity (2026-12-08)

A scratch-only direct-mapped 128-slot Position pool was tested against
the exact Span blob `e573dbfad6134c4accce7d4a50a0205406e0a711` in
PR #192, using PHP 8.4.24 NTS. The pool keys by byte offset and checks
all coordinate values before reusing a Position. It is deliberately
a static prototype with one source per benchmark process, not a
proposed global or production cache. Position and SourceLines were
minimal harness equivalents.

Sixty interleaved independent process samples (five per variant,
layout and runtime) each construct 60,000 spans from 15,000 groups
of overlapping ranges, read both endpoints and serialize the graph.
Tracing JIT activation was checked. Coordinate checksums agree across
all samples in each layout. Live memory deltas after full endpoint
materialization were 23.14 / 20.39 MiB (baseline / pool) in local order,
and 23.14 / 23.14 MiB in shuffled order. Median materialization times:

| Layout | Plain baseline / pool | OPcache baseline / pool | JIT baseline / pool |
|---|---:|---:|---:|
| Local | 43.10 / 54.72 ms | 41.39 / 45.66 ms | 51.15 / 48.30 ms |
| Shuffled | 52.54 / 63.20 ms | 46.79 / 55.37 ms | 59.05 / 64.32 ms |

The local-order serialized graph shrank from 16.66 to 13.83 MiB,
but this is not wire-compatible. The counterexample constructs two
unmaterialized packed spans, merges them, and creates an independent
span with coordinates equal to the first. The reference keeps the
merged start, merged end and independently created start distinct
from the corresponding original endpoints. The pool introduces all
three aliases, including after a serialization round trip. Coordinate
digests agree, but serialized digests differ and the four-span graph
changes from 1,096 to 713 bytes. Locality-dependent pooling is therefore
rejected under the existing identity and serialization constraints,
even if a source-local implementation avoids cross-source retention.
A virtual-property Position prototype is also incompatible with the
current readonly declaration (PHP rejects readonly hooked properties).

Decision: no production change. Do not substitute coordinate equality
for object-graph equivalence. The next candidate should target partial
materialization while preserving merge and serialization aliasing,
rather than intern independently created endpoints. Full parser
benchmarks were not run locally; no official gate or threshold changed.


## 5.22 Partial packed endpoint materialization (2026-12-08)

Two scratch-only variants were compared with the exact Span blob
`e573dbfad6134c4accce7d4a50a0205406e0a711` (PHP 8.4.24 NTS).
Both retain the existing property layout. The sign-bit variant complements
the packed word after the first endpoint read and excludes partially
materialized spans from packed merge/equality/translation fast paths.
The alternative stores the packed word as a decimal string after the first
read, preserving the integer-only hot-path predicates at the expense of
allocating a string. Both return to the fully materialized state after the
second endpoint read. SourceLines and Position were minimal harness
equivalents, not a full parser checkout.

Ninety randomized, interleaved independent process samples (five per
variant, runtime and read pattern) constructed 60,000 overlapping spans
and read either the start or both endpoints. All value checksums matched
within each read pattern. Selected plain-PHP medians:

| Metric | Reference | Sign bit | String marker |
|---|---:|---:|---:|
| Construction, start-only run | 18.233 ms | 17.563 ms | 18.371 ms |
| Start-only read | 34.588 ms | 20.626 ms | 25.506 ms |
| Both-endpoint read | 42.437 ms | 45.344 ms | 49.204 ms |
| Start-only live heap delta | 23.138 MiB | 16.645 MiB | 19.384 MiB |
| Both-endpoint live heap delta | 23.138 MiB | 23.138 MiB | 23.138 MiB |

Under tracing JIT, construction medians for start-only runs were
14.115 / 14.126 / 17.411 ms (reference / sign / string); start-only
reads were 33.883 / 22.992 / 26.380 ms. These are isolated medians,
not evidence of an integrated parser speedup. The sign-bit variant
reduced start-only live allocation by 28.1% but did not improve full
materialization memory. The string marker recovered less memory.

A deterministic 10,000-graph sequence (240,000 operations per variant)
interleaved start/end reads, merge, equals, translation and serialization
across packed, indexed and position-built spans. Serialized graph and
merge-operand identity digests matched the reference for both variants;
raw PHP comparison digests differed. Mixed-representation raw comparisons
also generated 90 pre-existing conversion notices in each run.
The maximum packed word was exercised.

Minimal counterexample: construct two distinct packed spans with identical
coordinates, read only the start of the first and the end of the second,
then compare the objects using PHP's == operator. The reference returns
true; both partial variants return false. The public documentation advises
equals() rather than comparing representation-dependent objects with ==,
so this is an observable compatibility difference, not proof that a
documented equality guarantee was violated.

Decision: defer both candidates under the investigation's conservative
compatibility constraints. Do not add a new runtime representation solely
for partial reads without evidence of actual parser/consumer locality and
an explicit compatibility decision. Preserve the already-approved packed
merge and direct fragment translation candidates. Next, investigate cursor
bounds and redundant reads using actual cursor invariants rather than
runtime-mode selection. No production code or performance gate changed;
full parser execution was unavailable locally.


## 5.23 Cursor expectation predicates (2026-12-08)

The reference TokenCursor blob is
`0aeed6928b7d1763a9fad96a6224d14b8f82983d`. The expectation predicates
in expectKind, expectSpan and expectHandle test both a null column and
the existence of an indexed element. PHP isset already returns false
for a null array or missing index. Four alternatives were evaluated
in a standalone PHP 8.4.24 harness: coalescing to null, explicit signed
bounds, coalescing with the null-column guard retained, and isset without
the separate null guard. The three expectation methods were copied
from the reference; surrounding cursor, diagnostic and span behavior
was modeled with small stand-ins, not the complete library.

Each variant and the reference ran the same deterministic 2,000
navigation sequences (200,000 operations per run), including listed
and columnar cursors, missing indexes, EOF, marks, restores, mismatches,
and modeled cascade accounting. All five transcript SHA-256 digests
matched. This does not exercise the real ResourceBudget or generator.

The initial four-variant matrix ran 180 independent process samples
(five per cell). The confirmation compared reference, coalesce and
isset-only using 243 process samples (nine per cell). Each sample
performed three warm-up runs, then 80,000 expectations on a fresh
cursor; randomized process order, matching checksums, JIT activation
verified. Selected confirmation medians (milliseconds):

| Method / mode | Reference | isset-only | Coalesce |
|---|---:|---:|---:|
| expectKind / plain | 8.185 | 6.704 | 5.947 |
| expectKind / OPcache | 6.567 | 5.831 | 5.499 |
| expectKind / tracing | 2.654 | 2.775 | 2.726 |
| expectHandle / plain | 8.802 | 8.392 | 7.574 |
| expectHandle / OPcache | 7.654 | 7.083 | 7.084 |
| expectHandle / tracing | 3.186 | 2.978 | 3.216 |
| expectSpan / plain | 19.372 | 18.505 | 17.271 |
| expectSpan / OPcache | 17.387 | 16.393 | 16.544 |
| expectSpan / tracing | 9.279 | 10.001 | 9.871 |

Decision: restrict the candidate to the one redundant null check in
expectHandle. Its isolated median improved by 4.7%, 7.5% and 6.5%
respectively in the three modes, with overlapping sample ranges; these
are not full-parser gains. Leave expectKind and expectSpan unchanged.
The fallback condition remains identical for nullable columns, missing
indexes and mismatches, and no budget or cascade calls are removed.
New repository tests cover columnar mismatches, marks, real EOF vs
sentinel behavior and budgeted listed reads with endpoint identity.
Those tests and integrated measurements are still required. Do not
claim a speedup before the unchanged ADR-021 and full-parser gates
confirm the candidate; revert if the evidence does not justify it.


## 5.24 Serialization compatibility and bounded cache-key allocation (2026-12-08)

Two scratch serializers were evaluated on the exact Span blob
`e573dbfad6134c4accce7d4a50a0205406e0a711`. One explicitly calls the
existing resolver before returning the endpoints; the other decodes
and caches both packed endpoints directly, duplicating the packed
resolution logic. Both preserve materialization, unlike the earlier
rejected transient serializer.

Each variant matched the reference on 10,000 generated graphs (240,000
interleaved operations per run), including wire bytes, merge identity
and native comparison digests. All three runs emitted the same 90
mixed-representation conversion notices. The 135 interleaved process
samples (five per runtime, variant and representation) serialized
40,000 synthetic packed, indexed or eager spans. All serialized hashes
matched within each layout. Every variant retained the same
36.471 MiB peak live heap delta in this workload, including the output
string. Timing improvements were inconsistent across representations:
the direct packed decoder reduced the packed tracing-JIT median from
127.788 to 85.159 ms but regressed indexed OPcache from 99.897 to
117.627 ms. The duplicated resolver is not justified. Neither
serializer is included in production. Materialized object identity
remains unchanged.

A separate, independent allocation in KaririCodeCacheBridge::key
was identified: concatenating the length-prefixed namespace with a
large source allocates a source-sized temporary before hashing.
Incremental SHA-224 removes that copy without changing the input
byte sequence, digest, cache namespace or external object contract.
The chosen hybrid retains one-shot hashing below 1 MiB, where
incremental initialization overhead can dominate. The threshold is
a conservative implementation choice, not a measured universal optimum.

Both incremental and hybrid keys matched the original formula for
10,011 deterministic random and boundary cases, including arbitrary
binary bytes and namespaces, the cutoff and adjacent sizes, and a
16 MiB input. This checks equivalence, not hash collision resistance
beyond the unchanged SHA-224 algorithm.

The initial key experiment used 150 samples; the hybrid confirmation
used 252 interleaved independent processes, seven per size, runtime
and variant. PHP 8.4.24 NTS, tracing JIT activation verified separately.
Source generation and one warm-up call are excluded. At 4 MiB each
sample hashes the same source five times; at 1 MiB, eight times.

| Size / mode | Reference median | Hybrid median | Peak live delta, reference / hybrid |
|---|---:|---:|---:|
| 1 MiB / plain | 5.717 ms | 5.890 ms | 1,052,936 / 384 B |
| 1 MiB / OPcache | 5.761 ms | 5.397 ms | 1,052,936 / 384 B |
| 1 MiB / tracing | 5.868 ms | 5.651 ms | 1,052,936 / 384 B |
| 4 MiB / plain | 20.246 ms | 13.563 ms | 4,198,688 / 384 B |
| 4 MiB / OPcache | 19.033 ms | 15.120 ms | 4,198,688 / 384 B |
| 4 MiB / tracing | 18.579 ms | 14.851 ms | 4,198,688 / 384 B |

At 1 MiB plain-PHP timing is slightly worse; the memory benefit remains.
The measured delta is heap allocation during key generation, not total
AST serialization memory or process RSS. Small-key medians fluctuate;
the hybrid preserves the previous algorithm below the cutoff.

Decision: publish only the bounded cache-key allocation candidate and
a cache boundary regression test for exact keys and external object
identity. The new integration test covers actual bridge put/get with
binary input around the cutoff. The synthetic measurements use the
same key formulas but not the complete bridge or parser. The earlier
PR CI passed; this revision still requires integrated gates.
No change to serialization, hashing strength, cache key namespace,
external object format, depth guard or ADR-021 thresholds.


## 5.25 Proven unbudgeted malformed-interpolation suffixes (2026-12-08)

The reference StringInterpolation blob is `ad1be573e2e522a5bab859998c9c5905dd2d9bae`
and InterpolationSource is `84ce0667ecfb68805e8f98b7dcd169a312122dc8`.
Repeated unclosed braced probes can scan progressively shorter suffixes.
The earlier unconditional negative shortcut was rejected because it
discarded diagnostics and resource-budget operations.

This candidate runs the first failed probe unchanged, then attempts
one conservative byte-mask proof per literal: only ASCII name bytes,
digits, whitespace, dollar signs and opening braces, optionally followed
by a single terminal quote separated by whitespace or an opening brace.
The terminal-quote case excludes any __halt_compiler spelling in the
suffix, because halt state can change whether the quote is lexed.
Other contexts (comments, escapes, raw closing braces, control bytes,
non-ASCII bytes, adjacent binary-string prefixes, tags, etc.) are not
proven and retain the reference path. The skipped alphabet contains
no path to lexical errors or a closing brace in the inspected lexer.
A terminal quote still passes through the actual fragment lexer on
each retry, so its relative diagnostic is emitted in the current bag
and cascade state, including truncation. The original opener remains
the location of the parse diagnostic. Any non-null ResourceBudget
disables both proof construction and use; all original scanning,
checkpoint, charge and recovery calls remain unchanged.

The exact candidate InterpolationSource was linted and tested locally
with the exact reference Span, using minimal supporting Position and
SourceLines harness classes. A deterministic 10,000-input randomized
test made 80,000 cache queries; 36,624 eligible queries matched a
Zend token_get_all cross-check of closing braces, quote locations and
bad-character tokens. This is NOT a full KaririCode diagnostic oracle.

Fifty independent plain-PHP process samples (five per variant/size,
randomized order) used the same repeated malformed suffix fixture
with a terminal double quote. The timed model uses Zend token_get_all
on each suffix, not the KaririCode parser. Matching quote-position
checksums were required. Submitted suffix bytes exclude the synthetic
PHP open tag, the one mask-proof scan and outer interpolation scanning.

| Openers | Reference suffix bytes | Candidate suffix bytes | Model median, reference / candidate |
|---|---:|---:|---:|
| 250 | 188,250 | 1,749 | 3.728 / 0.174 ms |
| 500 | 751,500 | 3,499 | 14.812 / 0.335 ms |
| 1,000 | 3,003,000 | 6,999 | 57.226 / 0.628 ms |
| 2,000 | 12,006,000 | 13,999 | 225.402 / 1.183 ms |
| 4,000 | 48,012,000 | 27,999 | 970.655 / 2.658 ms |

The submitted suffix work changes from quadratic to linear in this
restricted fixture. This does not establish linear total parsing for
arbitrary malformed literals or budgeted parsing. The new integration
test compares actual fragment lexer diagnostics (including serialized
spans, cascade suppression and truncation) for every restart offset
in short eligible fixtures, and checks rejection of unsafe contexts.
The existing resource-accounting regression continues to apply.
The real lexer test, complete parser differential and corpus
performance gates have not been executed locally; Composer and direct
Git transport remain unavailable. Treat this as a candidate and
withdraw if any diagnostic or budget contract differs.

## 5.26 Empty-child inherited table sharing (2026-12-08)

The PR #192 run 48173763146 on 22aa9ff passed the new actual-lexer
suffix-proof tests, but failed PHPStan (test cognitive complexity 22),
Psalm (two InvalidLiteralArgument findings), the architectural
cyclomatic limit (braced 11 > 10), and the named-argument conformance
test (two calls). The repair extracts recoveryFragmentTokens and
a test observation helper, uses strict in_array byte membership,
and names the strspn/stripos arguments. No threshold was changed.
The corrected InterpolationSource blob
`85a072e7e8a80dc935f7dd4ca292e37643c74628` passed PHP lint and the
same 80,000-query / 36,624 eligible Zend-tokenizer cross-check.
Integrated gates must confirm the repair.

Inheritance::properties and ::methods (reference blob
`43ccc8d721100d11001a36ed5878e2e8a8d8d13d`) copy all inherited
entries even when the child's own table is empty. In that case
there are no redeclarations to check and the copied keys and
member objects have exactly the parent's order and identity.
Assign the parent's array by value instead: PHP's copy-on-write
shares the table until a mutation. Keep the full existing
redeclaration paths, abstract verification, override diagnostics
and interface assignment. Constants remain unchanged because
private constants must be filtered. No custom overlay or persistent
map is introduced.

The standalone PHP 8.4.24 model reproduces the empty-child
copy loops and the proposed assignments, using simple shape/member
stand-ins. It does not execute the actual linker or variance checks.
20,000 randomly generated branching inheritance operations with
own entries, replacement and unset operations matched strict array
identity/order comparisons before and after mutations, including
all 20,001 final shapes. 126 independent process samples (seven per
variant, layout and runtime, shuffled order) built 1,000 descendants,
retaining all shapes. Root construction and checksum generation were
outside timing; all order checksums matched within each cell. No
explicit warm-up; tracing JIT availability was verified separately.
The measured deltas are live PHP heap after the copy loop, not
total parser memory.

| Fixture | PHP plain ms, reference / COW | OPcache ms | Tracing JIT ms | Live heap MiB |
|---|---:|---:|---:|---:|
| 64 methods + 64 properties, empty children | 6.539 / 0.135 | 5.865 / 0.161 | 4.867 / 0.419 | 5.093 / 0.103 |
| 256 methods + 256 properties, empty children | 28.457 / 0.135 | 28.068 / 0.124 | 20.774 / 0.460 | 23.648 / 0.103 |
| 64 + 64, own entries every tenth child | 14.409 / 1.671 | 16.471 / 1.668 | 11.938 / 3.103 | 18.733 / 2.043 |

The model has no diagnostic work and the savings cannot be
extrapolated to end-to-end parsing. The empty-table path does
constant-time array assignment instead of per-entry copying;
writes to shared tables may still cause copies, and classes with
own members still traverse the parent's tables. This is not a
general linearity claim for inheritance. The new actual linker
regression verifies order, member and scope identity, mutation
isolation, private members, and private constant filtering.
Full Zend oracle, PHPUnit, static analysis, mutation and corpus
gates remain necessary. No change to the ADR-021 lock.


## 5.27 Selective mutation closure: suffix state and cache allocation (2026-12-08)

Run 48175248456 on 2051dde passed PHP 8.4/8.5 preflight,
static analysis, architectural complexity and PHPUnit, PHP 8.6
differential, and dependency review. The selective mutation job
147864594139 failed: 165 generated, 147 killed, 18 escaped,
100% mutation coverage, MSI 89.09% below the unchanged 90% gate.
The integration-verdict job itself returned success; the workflow
as a whole failed. Do not treat that verdict as mutation approval.

The surviving diffs included equivalent or work-only variants:
negative sentinel tuple elements, the one-attempt guard, zero
and terminal-quote boundaries, reversal of the retry offset,
removal/negation of the failed-probe memo, and the hashing cutoff.
The rejection state is now a single false value (null unattempted,
tuple proven), removing unnecessary sentinel arithmetic. It
preserves the one-attempt bound and all prior lexer behavior.
The exact corrected source blob
`ff6c58e83584778f0daf290ac53e73fde08de710` was linted locally and
passed the previous 80,000-query randomized oracle (36,624 eligible)
and ten additional state assertions. These use supporting harness
classes, not the full parser.

The added tests protect zero-offset proof, immutable first proof,
one rejected attempt, quote boundaries, actual skipped retry tokens,
and a successful fragment's ability to leave the proof attempt
available for a later failed fragment. The retry assertions inspect
the internal recovery result specifically to detect work-only
mutants that preserve outward diagnostics.

The cache key digest tests alone cannot distinguish the one-shot
and incremental branches. A live-heap regression test now exercises
the actual external bridge get() at exactly 1 MiB and 4 MiB with
a generous 512 KiB incremental-allocation ceiling. In an isolated
PHP 8.4.24 key-formula probe, the reference allocated 288 bytes
at both sizes; the inclusive-cutoff mutant allocated 1,052,840
bytes at 1 MiB, and the reversed-cutoff mutant allocated
1,052,840 / 4,198,592 bytes. The 10,011 key differential still passes.
These are local formula measurements, not the actual PHPUnit
allocation result. No timing assertions, mutation exclusions,
threshold changes, or new optimization are introduced.

The updated integrated PHPUnit and Infection gates must establish
the final result; local Composer/Infection are unavailable.


## 5.28 Exclusive cache-key strategy and mutation closure (2026-12-08)

PR #192 was merged as a0c4bd35147276711dc1e9c82cebfbf9d7552769
after CI run 48176558248 passed. Selective mutation job 147869253300
reported 157 generated, 156 killed, 1 escaped, 100% mutation coverage,
and 99.36% MSI. The remaining ReturnRemoval mutation removed the
early return of the small-input SHA-224 branch, falling through to
incremental hashing. It preserves key bytes but removes the intended
small-source specialization.

Make the hashing strategies mutually exclusive and return their common
prefixed digest once. This expresses the intended control flow directly
and prevents accidental fall-through without mutation exclusions,
timing assertions, extra state or changes to the 1 MiB cutoff. Removing
the common return now violates the declared string return type in
both branches. The original mutation is not claimed to have been
killed by a new test: its fall-through structure no longer exists.

An isolated PHP 8.4.24 harness copied the original and revised key
formulas and manually reproduced both return-removal transformations.
10,012 deterministic binary/random and boundary keys matched for
reference, original mutant and revised formula. Removing the revised
return raised TypeError for both a short source and the 1 MiB boundary.
225 independent randomized process samples (five per runtime, variant
and source size) measured the reference, revised formula and old mutant
at 32 B, 1 KiB, 64 KiB, 1 MiB and 4 MiB. At 32 B, 100,000 calls
took median 22.321 / 21.963 / 38.592 ms in plain PHP, 21.108 /
21.974 / 34.620 ms with OPcache, and 19.376 / 20.384 / 31.346 ms
with tracing JIT. The old mutant is materially slower for this
small-input workload. The revised and reference timings vary
(e.g. at 4 MiB OPcache 21.235 / 23.146 ms for eight calls), so
no speedup or strict timing equivalence is claimed. Peak live heap
deltas remained 472 B at 1 and 4 MiB in all modes and variants.
These are standalone formula measurements, not a parser benchmark.

The external bridge integration test now also covers empty, one-byte
and two-byte binary sources. Keep the existing large-key allocation
regression. The actual Infection run on this follow-up must determine
the resulting mutation score; the local manual mutation demonstration
is not an Infection result. No gate or threshold has been changed.

## 5.29 Evidence-driven JIT engineering closure (2026-12-09)

Starting from consolidated `main` `8cdc7514949f3f6389925f15efa7ac7439cd536d`
(measured production revision `2cc6bcd42005e582de0c08d58eaf505c02a80604`), an
evidence-driven JIT closure investigated the remaining tracing JIT wall-clock
deficits against `nikic/php-parser` on PHP `8.4.28`, `8.5.13`, and `8.6.0`
(Ubuntu 24.04 container, `Linux 6.18.65 x86_64`, `Intel Xeon @ 2.30GHz`,
pinned CPU 0, Valgrind `3.22.0`; hardware PMU counters unavailable).

### Root-cause attribution (tracing JIT Cachegrind `p1 − p0`, PHP 8.4.28 `nikic`)

Under PHP 8.4.28 tracing JIT, KaririCode executes fewer total instructions
than `nikic/php-parser` (`376.45 M → 367.95 M` vs `413.82 M Ir`, `0.889×`),
yet runs a smaller fraction inside JIT-compiled native code (`20.5% → 21.3%`
vs `34.2%`). Two structural costs form the PHP 8.4 Pareto frontier:

- `abstract class Node` polymorphic parameter/return/property checks (`34.70 M`
  vs `6.23 M Ir`, `5.6×`), where `Z_OBJCE_P(val) == Node_ce` fails 100% of the
  time on concrete subclasses.
- Immutable `Node` + cloned `Span` value-object lifecycle and typed property
  writes (`74.47 M` vs `50.90 M Ir`, `1.46×`).

OPcache SSA and JIT IR inspection (`0x20000` / `0x1000000`) confirmed that PHP
8.5 and 8.6 resolve this gap natively via single-trace `Span|int` union
compilation (1 trace vs 3 in 8.4), `CALL/4 → CALL/3` verification lowering,
tailcall VM dispatch (`execute_ex` `20.83 M → 16.74 M Ir`), and `DO_UCALL`
private-method devirtualization.

### Accepted and rejected experiments

| ID | Decision | Summary | OPcache `nikic` Ir (Ratio) |
|---|---|---|---|
| **E1** (`aa55dff`) | **ACCEPTED** | Positional 2-arg calls in `Span::merge()`/`mergePacked()`, `NativeTokenStream::lineStart()`, hoist `$t->span->start` hook read out of `StringInterpolation::fragmentTokens()` loop (property-hook aborts `8 → 0`) | `513.62 M` (`0.682927`) |
| **E2** (`6aeac7f`) | **ACCEPTED** | Empty-attribute fast-return in `Node::extent()`, `catch (\Throwable)` replacing `finally` in `ExpressionParser::parseTarget()`, columnar fast path in `parseArgument()` + `parseArgumentStreamed()`, remove hot `COALESCE`/`FETCH_CLASS_CONSTANT` in `plainString()`, `parseClassBody()`, `endStatement()`, `parseIf()` | `512.38 M` (`0.681276`) |
| **E3a** *(reverted)* | **REJECTED** | ADR-022 deferred hypothesis: store `TokenCursor` in `ExpressionParser::$cursor` across 66 private methods. Regressed OPcache Ir (`+0.71 M`) and tracing JIT (`8.5.13`: `1.035 → 1.082`) because `final class TokenCursor` `RECV` is faster than `FETCH_OBJ_R` + refcount churn | `513.09 M` (`0.682221`) |
| **E4** (`c6afae7`) | **ACCEPTED** | `TokenCursor::joinPrevious()` + `joinSpanToOffset()` replacing 37 `join(..., previousHandle())` sites; remove 16 redundant `$kinds !== null &&` guards before `isset()` | `510.02 M` (`0.678139`) |
| **E5** (`0c7048c`) | **ACCEPTED** | Eliminate remaining `COALESCE`/`FETCH_CLASS_CONSTANT` in `TokenCursor`, inline columnar `peekKind(1)` in `dispatchStatement()`, cache `$pos`/`$lexemes` in `ExpressionParser::parse()` leaves, fast-path `parseModifiers()`, guard `appendParameterComments()` on `$this->comments->byToken !== []` | `509.20 M` (`0.677050`) |
| **E6** (`b9da3f7`) | **ACCEPTED** | `TokenCursor::joinExpect()` fusing delimiter expect + span join; avoid unused `consumeHandle()` in plain member/static calls; hoist `TokenKind` locals in `NativeTokenStream::project()` (91 vs 132 JIT IR ops), prioritize `LeftParen` (`id === 40`), guard `skip()` with `$last > $i` | `509.10 M` (`0.676919`) |
| **E7** (`0d3f51d`) | **ACCEPTED** | `\strlen($written) <= 3` guard before `\strtolower()` in `Deprecations::noteTypeName()`, `private const array` terminator lists (`BLOCK_END`, `IF_ALT_END`, `ENDIF_END`, `READONLY_CLASS`), columnar fast-return in `parseAttributeGroups()`, migrate 11 remaining `expectHandle()`+`join()` sites to `joinExpect()` | **`507.01 M` (`0.674144`)** |

### Supplied integrated verification (`f715a77`)

The following figures describe the author-supplied experiment, not the
later independent GitHub Actions runs. See the [official post-197 snapshot](../benchmarks/jit-engineering-closure/OFFICIAL-CI.md)
and [independent mutation follow-up](../benchmarks/jit-engineering-closure/CI-MUTATION-FOLLOWUP.md)
for the separately measured production and selective CI results.

- **ADR-021 instruction gate (OPcache, JIT disabled, unchanged baseline):**
  `nikic` **`0.674144`** (−1.39% vs `2cc6bcd`), `symfony` **`0.673533`**
  (−1.21%), `own` **`0.677628`** (−1.50%) — all pass with 2.65%–3.45% headroom.
- **Tracing JIT Cachegrind (`8.4.28` `nikic`):** steady Ir `376.45 M → 367.95 M`
  (−2.26%), JIT native share `20.5% → 21.3%`, trace aborts `952 → 780` (−18.1%),
  blacklists `858 → 715` (−16.7%), `named_arguments` −41%, `class_constants_enums`
  −29%, `coalesce_fallback` `0.57 M` (vs `7.15 M` nikic).
- **Same-host paired tracing JIT (`HEAD` vs `2cc6bcd` vs `nikic`, `10×15`, CPU 0):**
  `HEAD` improved fastest-sample ratio vs `nikic` in `9/9` cells, won `4/9` cells
  against `2cc6bcd` with 95% CI strictly below `1.000` (`8.4 symfony 0.986`,
  `8.5 nikic 0.977`, `8.5 symfony 0.977`, `8.6 symfony 0.977`), with no statistically
  established latency regression in those nine cells. PHP 8.4 `nikic` had an
  inconclusive +0.88% paired median change (95% CI `0.9911–1.0195`). The candidate
  led `nikic` on paired medians in `5/9` tracing JIT cells
  (all 3 PHP 8.6 cells + `8.5 own 0.986` + `8.5 symfony 0.973`).
- **9-lane × 4-engine matrix (`kariricode`, `nikic`, `microsoft`, `phpactor`, `5×5`):**
  `18/18` non-JIT wins preserved (`0.773–0.921`), `9/9` PHP 8.6.0 wins, `8.5.13`
  tracing (`own 1.001`, `nikic 1.031`, `symfony 0.987`), `8.4.28` tracing
  (`own 1.079`, `nikic 1.048`, `symfony 1.037`).
- **Memory & scaling:** 4 MiB retained live heap (`467,060,688 B`), peak
  allocated heap (`505,421,824 B`), and post-release memory (`25,041,320 B`)
  matched `2cc6bcd` to `0 B`; braced interpolation (`N=1600`) improved −4.0%.
- **Changed-line mutation gate (Infection `0.35.10`, PCOV, `--git-diff-lines --git-diff-base=8cdc751`):**
  `401` generated, `366` killed, `3` escaped (classified by the supplied investigation
  as equivalent bounds-guard mutants at `ExpressionParser.php:1846`; independent
  equivalence validation pending), `32` skipped, `0` timed out, `0` uncovered,
  **100% mutation coverage**, **99.19% covered-code MSI** (+9.19 pp above required threshold).
- **Full evidence package:** `docs/benchmarks/jit-engineering-closure/`.

## 5.30 Pratt trace-continuity experiment — B3 rejected (2026-12-09)

The supplied Path B B3 candidate avoided polymorphic operand-span dispatch
by fusing cursor offsets whenever its diagnostic bag was clean. Author-reported
tracing Ir fell from 367.95M to 364.15M (-1.03%); paired latency gains were mixed
and below the 3% practical margin. Independent CI 48295523213 rejected the
candidate: the regression for shared endpoint identity on a clean interpolated
assignment failed on PHP 8.4 and 8.5. A diagnostic-free parse does not prove that
operand spans are unmaterialized or that their reference topology matches
an offset-only reconstruction. Restore the exact production implementation of
ExpressionParser, TokenCursor and DiagnosticBag. Retain the independent
interpolation aliasing/serialization regression and the supplied streamed
parenthesized-operand span regression. Do not carry speculative APIs or
unverified performance claims into production. See [Path B review](../benchmarks/jit-engineering-closure/PATH-B-REVIEW.md).
The corrective revision `1c03744` passed [CI 48296576798](https://github.com/KaririCode-PHP/parser/actions/runs/48296576798):
3,595 tests, 168,741 assertions on PHP 8.4 and 168,742 on PHP 8.5,
23 skips in each suite, no failures. Both retained regressions passed;
PHP 8.6 differential, static analysis and integration verdict passed.
Mutation scope was `none` because the final diff has no production changes.
No new mutation score or performance gain is claimed.

## 5.31 A bound for unbudgeted malformed interpolations (2027-01-02)

5.25 proves one kind of suffix. Every other unclosed `{$` or `${` still read
the rest of its literal again, so the time grew with the square of their
number. Such a literal is always an error, and a quoted one runs to the end of
the file, because the lexer finds no closing quote.

`InterpolationSource::MAX_UNCLOSED` stops these retries after 50, the default
budget of error recovery. The braces that follow in that literal are text, with
no node and no diagnostic of their own; a plain `$a` is still read. The first 50 keep every diagnostic, their order
and the recovery of a closed interpolation after them. Retries inside a proven
suffix do not count, and a non-null ResourceBudget keeps the earlier path and
its charges.

PHP 8.4 without OPcache, one run each, in milliseconds, for a double-quoted
string that repeats the unit:

| Unit | Before, 200 | Before, 400 | After, 1,000 | After, 2,000 | After, 4,000 |
|---|---|---|---|---|---|
| `{$` | 194 | 841 | 353 | 654 | 1,415 |
| `{$a ` | 100 | 443 | 300 | 683 | 1,341 |
| `{$a+` | 160 | 606 | 614 | 1,631 | 4,209 |
| `{$a {$b} ` | 276 | 951 | 1,409 | 2,891 | 5,434 |
| `${` | 183 | 730 | 446 | 964 | 1,933 |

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
