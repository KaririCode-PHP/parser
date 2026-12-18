# Implementation Decisions

This document records the rationale, scope, and contract verification for every production change accepted on `perf/jit-engineering-closure` (`aa55dff` → `f715a77`) and explains why optimization stopped at **E7**.

---

## 1. Accepted Production Changes

### E1 (`aa55dff`) — Hot-Path Named Arguments & Property-Hook Loop Aborts
- **Files:** `src/ValueObject/Span.php`, `src/Core/Lexer/NativeTokenStream.php`, `src/Core/Parser/Pratt/StringInterpolation.php`
- **Mechanism:**
  1. Cached `$aLines`/`$bLines` in `Span::merge()` and converted 2-argument internal calls in `Span::merge()` / `mergePacked()` to positional arguments (ARFA §30 only requires named arguments at ≥3 arguments), eliminating `zend_handle_named_arg` calls inside the hottest span-merging path.
  2. Extracted `NativeTokenStream::lineStart()` for comment line-start tracking and removed hot `??` checks inside `project()`.
  3. Hoisted `$origin = $this->source->span->start` outside the `foreach` loop in `StringInterpolation::fragmentTokens()`, eliminating all `8` `(property hook call)` JIT trace aborts per pass.
- **Contracts preserved:** Identical `Span` equality, serialization, lazy `Position` materialization, and interpolated coordinate translation.

### E2 (`6aeac7f`) — `Node::extent()`, `parseTarget()` Exception Unwind, and Columnar `parseArgument()`
- **Files:** `src/Core/AST/Node.php`, `src/Core/Parser/Pratt/ExpressionParser.php`, `src/Core/Parser/PhpParser.php`
- **Mechanism:**
  1. Added `$this->attributes === []` fast-return in `Node::extent()` to skip hash lookup and `COALESCE` on the >95% of AST nodes with no attributes.
  2. Replaced `try { ... } finally { --$this->targetDepth; }` with `try { ... } catch (\Throwable $e) { --$this->targetDepth; throw $e; } --$this->targetDepth;` in `ExpressionParser::parseTarget()`, removing `FAST_CALL` opcodes that abort tracing JIT traces.
  3. Split `ExpressionParser::parseArgument()` into a columnar fast path + `parseArgumentStreamed()` fallback, avoiding eager lexeme reads and `accept()` calls for ordinary positional arguments while preserving exact streaming/budget checkpoints.
  4. Eliminated hot `COALESCE` / `FETCH_CLASS_CONSTANT` sequences in `plainString()`, `parseClassBody()`, `endStatement()`, and `parseIf()`.

### E4 (`c6afae7`) — `TokenCursor::joinPrevious()` and Redundant Null Guards
- **Files:** `src/Core/Token/TokenCursor.php`, `src/Core/Parser/PhpParser.php`, `src/Core/Parser/Pratt/ExpressionParser.php`
- **Mechanism:**
  1. Introduced `TokenCursor::joinPrevious(Span|int $start): Span` and `joinSpanToOffset(Span $start, int $b, Span $blank): Span` (3 params, within ARFA §13 budget), replacing 37 `$cursor->join(..., $cursor->previousHandle())` call sites. This removes a method call (`previousHandle()`), a union `VERIFY_RETURN_TYPE(Span|int)`, and a second union `RECV(Span|int)` per constructed statement/expression.
  2. Removed 16 redundant `$kinds !== null &&` checks immediately preceding `isset($kinds[...])` (in PHP, `isset($null[$idx])` is defined and returns `false`).

### E5 (`0c7048c`) — Remaining Cursor `COALESCE`, Statement Lookahead & Parameter Comments Guard
- **Files:** `src/Core/Token/TokenCursor.php`, `src/Core/Parser/PhpParser.php`, `src/Core/Parser/Pratt/ExpressionParser.php`
- **Mechanism:**
  1. Replaced `??` with `isset()` ternary across `TokenCursor::check()`, `match()`, `isAtEnd()`, `rereadLexeme()`, `rereadSpan()`, and `previousKind()`.
  2. Inlined columnar `peekKind(1)` in `PhpParser::dispatchStatement()` and cached `$pos`/`$lexemes` for leaf operands in `ExpressionParser::parse()`.
  3. Fast-pathed modifierless declarations in `PhpParser::parseModifiers()` and extracted `appendParameterComments()` guarded by `$this->comments->byToken !== []` in `PhpParser::parseParameter()` (preserving cyclomatic complexity ≤10 and exact PHP 8.6 parameter doc-comment binding).

### E6 (`b9da3f7`) — `TokenCursor::joinExpect()` & `NativeTokenStream::project()` Loop Specialization
- **Files:** `src/Core/Token/TokenCursor.php`, `src/Core/Parser/Pratt/ExpressionParser.php`, `src/Core/Lexer/NativeTokenStream.php`
- **Mechanism:**
  1. Added `TokenCursor::joinExpect(Span|int $start, TokenKind $kind): Span` fusing delimiter expectation (`expectHandle`) with `joinPrevious` in one monomorphic fast path (preserving `tickCascade()` and full mismatch/streaming fallback).
  2. Eliminated unused `consumeHandle()` allocations for plain identifier member/static accesses (`advance()` + `joinPrevious()`).
  3. Hoisted hot `TokenKind` enum cases into local variables before the `NativeTokenStream::project()` loop (per IR Probe P-IR1: 91 IR / 1 C call vs 132 IR / 4 C calls), prioritized `LeftParen` (`id === 40`), and guarded `self::skip()` with `$last > $i`.

### E7 (`0d3f51d`) — Constant Terminator Lists, Short Type-Name Guard & Remaining `joinExpect()` Sites
- **Files:** `src/Core/Parser/Deprecations.php`, `src/Core/Parser/PhpParser.php`, `src/Core/Parser/Pratt/ExpressionParser.php`
- **Mechanism:**
  1. Guarded `\strtolower($written)` in `Deprecations::noteTypeName()` with `\strlen($written) <= 3` (all unqualified deprecated type names in `TYPE_NAMES` are ≤3 bytes), eliminating ~2,400 string allocations per `nikic` corpus pass.
  2. Hoisted repeated inline terminator/modifier arrays to `private const array` (`BLOCK_END`, `IF_ALT_END`, `ENDIF_END`, `READONLY_CLASS`).
  3. Added columnar fast-return `[]` in `PhpParser::parseAttributeGroups()` when the current token is not `AttributeStart`.
  4. Migrated 11 remaining `expectHandle()` + `join()` pairs in `PhpParser` and `ExpressionParser` to `$cursor->joinExpect()`.

### Contract & Mutation Closure (`f715a77`)
- **Files:** `src/Core/Parser/PhpParser.php`, `tests/Integration/JitClosureContractsTest.php`
- Replaced discarded boolean-and `((...) && $cursor->step())` in `PhpParser::endStatement()` with explicit `if (...) { $cursor->advance(); }` and added `JitClosureContractsTest` covering `TokenCursor::joinExpect()` cascade-window ticking, columnar-vs-streamed equivalence, `Span::merge()` contracts, `Node::extent()`, `NativeTokenStream` comment/cast identity, and `Deprecations::noteTypeName()`.

---

## 2. Why No New ADR Was Created

Every accepted change preserves all existing public APIs, AST/Span representations, error recovery semantics, streaming memory bounds, resource accounting, and ARFA 1.3 / Spec V4.3.3 constraints. No architectural contract changed (ADR-014, ADR-020, ADR-021, and ADR-022 remain fully intact), so documenting all experiments in `SPEC-004 §5.29` and this evidence directory is sufficient without introducing a redundant ADR.

---

## 3. Stopping Criterion

Optimization stopped after **E7** because post-E7 tracing JIT Cachegrind (`p5_final_cachegrind`) proves that the remaining ~4–8% wall-clock gap on PHP 8.4.28 is dominated by **irreducible architectural contracts** (`abstract class Node` polymorphic type checks `+28.5 M Ir`, immutable `Node`/`Span` object lifecycle `+11.7 M Ir`, typed property writes `+11.9 M Ir`) rather than avoidable parser overhead. Closing that remaining PHP 8.4 gap would require weakening native PHP typing, dropping AST immutability, or duplicating the parser engine — all explicitly forbidden by Section 9.
