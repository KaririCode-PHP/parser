# Chapter 3 — The Indexed Native Path & Columnar SoA (`ADR-013` & `ADR-014`)

> **Core thesis:** Letting C (`PhpToken::tokenize()`) scan bytes and storing tokens as three parallel token columns plus shared source metadata reduces projected-token allocations; a bounded indexed route complements streaming. The native tokenizer still allocates PhpToken objects.

---

## 3.1 Two Execution Paths, One Grammar Contract

KaririCode Parser must serve two conflicting workloads without duplicating the parser:

1. **Everyday PHP files (`<= 64 KiB` and `<= 16,384` tokens):** Latency-sensitive; needs maximum throughput and minimum object allocation.
2. **Multi-megabyte or budgeted/untrusted inputs (`> 64 KiB`, `> 16,384` tokens, or `ResourceLimits` set):** Memory- and DoS-sensitive; must stream tokens with $O(1)$ cursor buffer (`<= 3` tokens retained) and cooperative cancellation checkpoints (`ADR-013`).

```mermaid
flowchart TD
    SRC["Input PHP Source"] --> GATE{"budget === null\nAND strlen <= 64 KiB?"}
    GATE -->|No| STREAM["Streaming Path (ADR-013)\nPhpLexer generator -> TokenCursor (buffer <= 3 tokens)"]
    GATE -->|Yes| PROBE["Transactional Native Probe (ADR-014)\nNativeTokenStream::columns() via PhpToken::tokenize()"]
    PROBE -->|"<= 16,384 tokens & 0 lex errors"| COL["Columnar SoA TokenCursor\n(kinds[], lexemes[], offsets[], SourceLines)"]
    PROBE -->|"Declined (lex error / >16,384 tokens)"| STREAM
    COL --> PARSER["Single Shared PhpParser + ExpressionParser"]
    STREAM --> PARSER
```

---

## 3.2 Five Strategies Behind `ADR-014` (`PR #145`)

Each strategy is backed by a standalone runnable script in [`examples/`](../examples/README.md):

1. **Delegate byte scanning to C (`07-engine-tokenizer.php`):** `PhpToken::tokenize()` runs Zend's generated C scanner at native speed; `NativeTokenStream::project()` normalizes PHP token differences into KaririCode's exact `TokenKind` stream.
2. **Columnar SoA instead of AoS objects (`02-objects-vs-columns.php`):** Building `Token` + `Span` + 2 `Position` objects per token allocates 4 Zend objects (~500+ bytes) for every punctuation mark (`;`, `(`, `)`, `,`) that never survives into the AST. Three token columns (`kinds`, `lexemes`, `offsets`) plus shared source metadata avoid constructing projected Token/Position objects for many discarded tokens. PHP packed arrays contain zvals, not unboxed C primitive vectors.
3. **Spans on demand (`03-spans-on-demand.php`):** In the synthetic example a subset of tokens bound nodes; `Span` objects are created lazily via `consumeSpan()` / `join()` and cached by token index.
4. **String-keyed enum dispatch & constant lookup sets (`01-enum-dispatch.php`, `06-lookup-sets.php`):** `match ($kind->name)` compiles to an $O(1)$ C hash jump table (`ZEND_MATCH`), whereas `match ($kind)` over enum cases compiles to an $O(K)$ linear chain of `FETCH_CLASS_CONSTANT` + `IS_IDENTICAL`. `isset(self::SET[$kind->name])` avoids linear `in_array()` scans.
5. **Direct column reads (`05-method-vs-column.php`):** Reading `isset($kinds[$pos]) ? $kinds[$pos] : $cursor->tokenKind()` avoids a PHP method call frame on every token inspection while preserving exact streaming fallback and budget checkpoints. *(Note: Edition 0.3 originally used `??`; Chapter 6 explains why `ADR-022` upgraded this to `isset() ? :` for Tracing JIT!)*

---

## 3.3 The Indexed-to-Streaming Cliff (`SPEC-004 §5.15, §5.17`)

At the exact `16,384 → 16,385`-token boundary, deterministic Cachegrind measured:

| Route on identical 16,385-token input | Steady Instructions (`Ir`) | Cause |
|---|---:|---|
| Admitted columnar SoA | `130.06 M` | Zero per-token `Token`/`Position` objects |
| Forced streaming (`PhpLexer`) | `413.91 M` | Eager `Token` + streaming cursor + PHP byte scanner |
| Normal fallback (probe rejected + replay) | `431.78 M` | Rejected native probe added only `17.87 M` (4.1%) |

**Critical design lesson:** Simply raising `MAX_INDEXED_TOKENS` to hide the cliff was **rejected** because unbounded native projection violates `ADR-013` peak memory guarantees on multi-megabyte inputs. Instead, `PR #191` mitigated the streaming side directly via **63-bit packed `Span`s** (Chapter 5) and **native bulk scanning** in `PhpLexer` (Chapter 4), preserving the measured streaming cursor behavior (`maxBufferedTokens = 1`, `allocatedPeakDeltaBytes = 0` for the cited fixture). Cursor buffering is not a constant-memory guarantee for retained source, AST or semantic state.

---

## 3.4 Equivalence Verification

An optimization that creates a fast path is only production-ready when tested against its observable contracts from the reference path:

- **Lexer identity:** 22,260 real PHP files + 6,000 fuzzed inputs + 1,000 randomized byte-level fuzz inputs (NUL bytes, invalid UTF-8, CR/CRLF/LF, heredocs, fragments) verified `0` token/comment/diagnostic diffs between `NativeTokenStream` and `PhpLexer`.
- **Transactional rollback:** Any lexical diagnostic during `NativeTokenStream::columns()` discards the probe and replays `PhpLexer` to preserve lexer/parser cascade suppression ordering; differential tests cover the observed cases.

The native probe may decline and the parser may try a bounded custom-lexer indexed probe before streaming. The byte/token limits are enforced by `PhpParser`, not a standalone guarantee of `NativeTokenStream::columns()`. See [PhpParser](https://github.com/KaririCode-PHP/parser/blob/4775254dcbee3190ec5e8f0b300cef2200852b83/src/Parser/PhpParser.php), [NativeTokenStream](https://github.com/KaririCode-PHP/parser/blob/4775254dcbee3190ec5e8f0b300cef2200852b83/src/Lexer/NativeTokenStream.php) and [Pratt, R8](../REFERENCES.md).
