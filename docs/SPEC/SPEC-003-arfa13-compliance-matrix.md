# SPEC-003: ARFA 1.3 / Spec V4.0 Compliance Matrix

**Version:** 4.0  
**Status:** Conformance Level 2  
**ARFA revision:** 1.3 (patent pending, supersedes 1.2 / Spec V3.2)  
**Last updated:** 2026-03-07

---

## Principles

| Principle | Code | Description |
|-----------|------|-------------|
| P1 | Immutable State Transformation | All state changes produce new values |
| P2 | Reactive Flow | Generator-backed, zero-copy streams |
| P3 | Adaptive Context | Incremental processing with structural sharing |
| P4 | Protocol Agnostic | Grammar registry accepts custom grammars |
| P5 | Continuous Observability | Every operation tagged with pass, code, timing |

---

## Compliance evidence

### P1 — Immutable State Transformation

| Component | Evidence |
|-----------|----------|
| All ValueObjects | `final readonly class` |
| AST nodes | `final readonly class Node`; `withAttribute()` returns clone |
| ParseResult | Immutable after construction |
| SymbolTable | Populated once during Bind pass; read-only thereafter |
| Token | `final readonly class Token` |

### P2 — Reactive Flow

| Component | Evidence |
|-----------|----------|
| `PhpLexer::stream()` | Returns `TokenCursor` (generator-backed) |
| `TokenCursor` | `\Generator`-backed; yields one token at a time |
| `KaririCodeDataFlowBridge::streamTokens()` | Exposes generator cursor to DataFlow ETL |
| Large file handling | Constant memory O(1) regardless of file size |

### P3 — Adaptive Context

| Component | Evidence |
|-----------|----------|
| `IncrementalParser` implementation | `src/Optimization/IncrementalParser.php` |
| `StructuralSharing` | Marks stable subtrees before re-parse |
| `AstCache` | LRU cache (32 entries); O(1) eviction via insertion-order array (ADR-005, GAP-7) |
| `AstCache` hash | xxh3 64-bit key (GAP-8); no source string retained in entries (GAP-9) |
| `ParseConfig::$incremental` | Flag activates incremental mode |
| `expandToBoundary()` | O(1) `isset()` boundary map; hoisted `strlen()` (GAP-3, GAP-4) |

### P4 — Protocol Agnostic

| Component | Evidence |
|-----------|----------|
| `GrammarRegistry` | Runtime registration of `Grammar` implementations |
| `PhpGrammar` | Default implementation for PHP 5–8.4 |
| `Contract\Grammar` | Interface contract; any grammar can be substituted |
| LSP / PHPStan / Psalm bridges | Same parser core, 4 different consumers |

### P5 — Continuous Observability

| Component | Evidence |
|-----------|----------|
| `Diagnostic::$pass` | Every diagnostic carries `PassKind` |
| `ParseResult::$passTimings` | Per-pass timing map (lex/parse/bind/typeCheck/optimize) |
| `DiagnosticBag::forPass()` | O(1) per-pass bucket lookup (ADR-007, GAP-12) |
| `DiagnosticBag::errors()` | O(1) error bucket lookup (ADR-007, GAP-12) |
| `DiagnosticFormatter` | Human-readable pass-annotated output |
| `LspDiagnosticBridge` | Machine-readable LSP format with pass attribution |

---

## Error code ranges

| Range | Pass |
|-------|------|
| 9500–9599 | Lexer |
| 9600–9699 | Parser / Syntax |
| 9700–9799 | Binder / Name Resolution |
| 9800–9899 | TypeChecker |
| 9900–9989 | Grammar / Plugin |
| 9990–9999 | Pipeline exceptions |

---

## Performance compliance (V4.0)

ARFA 1.3 does not specify numeric performance targets but requires that
performance-critical components are implemented with optimal asymptotic
complexity. The following table documents compliance at the algorithmic level.

| Component | Before V4.0 | V4.0 | Complexity delta |
|-----------|-------------|------|-----------------|
| `scanInlineHtml()` | `substr()` per char | `strpos()` 1 C call | O(h) alloc → O(1) alloc |
| `scanBlockComment()` | `substr()` per char | `strpos()` 1 C call | O(h) alloc → O(1) alloc |
| `scanInterpolatedStringFull()` | Closure alloc per string | Named method | O(s) alloc → O(0) alloc |
| `ExpressionParser::nud()/led()` | 11 IIFE closures | 11 named methods | O(1.6MB) → O(0) alloc |
| `BindingPower::left()/right()` | `empty()` per token | `$built` bool flag | fn-call → single read |
| `AstCache` eviction | O(capacity) foreach | O(1) `array_key_first()` | O(n) → O(1) |
| `TokenBuffer::push()` overflow | O(n) `array_shift()` | O(1) ring pointer | O(n) → O(1) |
| `DiagnosticBag::forPass()` | O(d) `array_filter()` | O(1) bucket read | O(d) → O(1) |
| `DiagnosticBag::errors()` | O(d) `array_filter()` | O(1) bucket read | O(d) → O(1) |
| `Token::isOneOf()` | `in_array()` + new array | `foreach` | alloc + O(n) → O(n) |
| `expandToBoundary()` | `in_array()` + `strlen()` per char | `isset()` + hoisted `$len` | O(4k) → O(k) |

**Full catalogue:** SPEC-004 — *Parser V4.0 Performance Optimisation Catalogue*

---

## Conformance level (ARFA 1.3 §6)

| Level | ARFA 1.3 definition | This component |
|---|---|---|
| 1 — Core | Synchronous pipeline, zero external dependencies, any PHP 8.4 runtime | ✅ declared (`extra.arfa.level = 1`) |
| 2 — Reactive | Futures/Promises, non-blocking event loop (e.g. Revolt + Fibers), concurrent pipeline, non-blocking I/O drivers; the loop is a required dependency | not targeted: a parser has no I/O to overlap, and a loop dependency would break the zero-dependency goal |
| 3 — Full | Reactive plus worker mode for long-lived processes | not applicable |

Earlier revisions used a component-specific 1–4 scale ("five passes",
"subtree graft", "parallel passes") that is not the ARFA definition; it is
withdrawn. Pipeline completeness is a feature, not a level: since 4.1.0 all
five passes run in `PhpParser::parse()` (Optimize = AST memoisation, ADR-009).

## ARFA 1.3 Errata Compliance

Every row except E-005 is enforced by `tests/Conformance/Arfa13ConformanceTest.php`,
so this matrix is a test result rather than a claim. The 4.0.0 table mis-stated
E-004 and E-008 and omitted E-006, E-010, E-011 and E-012.

| Erratum | Rule | Status | Enforced by |
|---|---|---|---|
| E-001 | No `jsonSerialize()` | ✅ | `testE001NoJsonSerialize` |
| E-002 | No property hooks on `readonly class` | ✅ | `testE002NoPropertyHooksOnReadonlyClasses` |
| E-003 | Backed enums only with a documented external contract | ✅ all enums are pure | `testE003BackedEnumsAreJustified` |
| E-004 | No `toArray()` / `fromArray()` | ✅ | `testE004NoToArrayOrFromArray` |
| E-005 | Documentation by substance, no padding | reviewed — 4.0.1 removed unsourced statistics from ADR-002 | — |
| E-006 | `final` on every concrete leaf class | ✅ `ParserException` is the extended family root | `testE006ConcreteClassesAreFinal` |
| E-007 | No property hooks with side effects | ✅ N/A — `src/` declares no hooks | — |
| E-008 | Section markers exactly 72 characters | ✅ 17 fixed in 4.0.1 | `testE008SectionMarkersAre72Characters` |
| E-009 | Conformance level in `composer.json` | ✅ `extra.arfa`: version 1.3, level 1 | `testE009ConformanceLevelDeclaredInComposer` |
| E-010 | One class-like per file | ✅ | `testE010OneClassLikePerFile` |
| E-011 | Semantic exception factories, no throw-site construction | ✅ 1 fixed in 4.0.1 | `testE011ExceptionsUseSemanticFactories` |
| E-012 | `declare(strict_types=1)` everywhere | ✅ | `testE012StrictTypesEverywhere` |

The same suite enforces the Spec V4.0 rules: no `Interface` suffix, value
objects are `final readonly class`, no redundant `readonly` inside readonly
classes, no `@package`/`@author`/`@license` tags, diagnostic codes unique and
inside 9500–9999.

## Quality gates (measured 2026-09-29, PHP 8.4.12)

| Gate | Result | Reproduce |
|---|---|---|
| Syntax | 167 / 167 PHP files pass `php -l` (src, tests, tools) | PHP 8.4.12 |
| Tests | 190 tests, 576 assertions, 0 failures | `composer test` |
| Static analysis | 0 errors, PHPStan 2 level 9 | `composer analyse` |
| Real-world corpus | 2,593 / 2,593 files: no diagnostic, no `ErrorNode` (8.6 MB) | `php tools/quality/corpus-parse.php` |
| Semantic passes | 2,593 / 2,593 files: Bind + TypeCheck add no diagnostic | `php tools/quality/corpus-parse.php --semantic` |
| Optimize pass | 58.1 KB file: full parse 38.7 ms, cache hit 0.006 ms (median of 15) | `php tools/quality/optimize.php` |
| Structural differential | 0 files with node-count differences vs nikic/php-parser (60+ categories); 129 / 129 interpolated strings with identical parts | `php tools/quality/differential.php` |
| Semantic round-trip | 2,593 / 2,593: nikic AST of original == nikic AST of our reprint | `php tools/quality/roundtrip.php` |
| Error recovery | 3,600 invalid mutants (6 seeds), 0 crashes: 99.8 % detected (1,198 / 1,200) on 2 untouched holdout seeds, 100 % on the 4 development seeds; first error ±1 line 94.2–97.2 %; exactly one error 78.2–83.7 % (nikic 72.0–77.2 %) | `php tools/quality/recovery.php 600 <seed>` |
| Built-in coverage | curated list 79.4 % of function, 69.2 % of class, 16.9 % of constant references; 100 % with runtime reflection | `php tools/quality/builtin-coverage.php` |
| Precedence | 49 / 49 shapes equal to the Zend grammar | `PrecedenceConformanceTest` |
| Invalid code | 20 / 20 `php -l` rejections + 15 recovery regressions reported; 7 valid look-alikes stay clean | `InvalidSyntaxTest`, `RecoveryRegressionTest` |
| Interpolation | 9 / 9 oracle cases, decoded literals included | `InterpolationConformanceTest` |
| Property-hook rules | 12 / 12 accept/reject decisions equal to the PHP 8.4 compiler | `PropertyHookRulesTest` |

Corpus: every `*.php` under this package's `vendor/`, excluding test and
fixture directories and files ≥ 60 KB (`tools/quality/bootstrap.php`). The
4.0.1 figures used an unrecorded file list of 2,703 files; from 4.1.0 on,
only the scripted filter is used.

### Remaining limitations

- Error recovery is a lexical heuristic borrowing CPCT+'s acceptance criterion, not CPCT+. Its single-token probes add only 0.4–1.5 pp of declaration retention over panic mode, and on four of six seeds it reports slightly more error lines per file than nikic (ADR-002 §7).
- 2 of 1,200 holdout mutants are still accepted without an error: invalid-code detection is high, not proven complete.
- The runtime-reflection fallback of `BuiltinRegistry` knows only the extensions loaded in the analysing PHP; the curated list is the portable baseline (ADR-004).
- Recovery mutants are synthetic single-token edits of library code, not recorded editing sessions.
- Throughput (≈ 1.7 MB/s here) was measured in the review sandbox; it is indicative, not a benchmark.

## File inventory

| Directory | Files | Lines |
|---|---|---|
| `src/AST` | 2 | 99 |
| `src/AST/Decl` | 17 | 721 |
| `src/AST/Expr` | 34 | 899 |
| `src/AST/Stmt` | 28 | 732 |
| `src/Attribute` | 1 | 14 |
| `src/Contract` | 8 | 115 |
| `src/Diagnostic` | 3 | 245 |
| `src/Enum` | 11 | 501 |
| `src/Exception` | 5 | 122 |
| `src/Grammar` | 2 | 145 |
| `src/Integration` | 4 | 185 |
| `src/Lexer` | 2 | 895 |
| `src/Optimization` | 2 | 121 |
| `src/Parser` | 2 | 1,465 |
| `src/Parser/Pratt` | 3 | 1,451 |
| `src/Parser/Recovery` | 2 | 218 |
| `src/Semantic` | 3 | 400 |
| `src/Semantic/Symbol` | 1 | 185 |
| `src/Token` | 2 | 267 |
| `src/ValueObject` | 7 | 157 |
| `src/Visitor` | 4 | 794 |
| **src total** | **143** | **9,731** |
| tests | 17 | 1,363 |
| tools/quality | 7 | 469 |
| docs | 13 | 3,158 |
