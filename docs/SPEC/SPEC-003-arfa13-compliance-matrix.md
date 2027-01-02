# SPEC-003: ARFA 1.3 / Spec V4.6.0 Compliance Matrix

**Version:** 4.1.0  
**Status:** ARFA 1.3 Conformance Level 1 (Core)  
**Specification:** KaririCode Specification 4.6.0, for which this matrix was written. The package declares 4.11.0 since 5.1.0; [QD-V4110](../quality/QD-V4110-COMPLIANCE.md) records its gates.  
**Last updated:** 2026-11-28

---

## Principles

| Principle | Code | Description |
|-----------|------|-------------|
| P1 | Immutable State Transformation | Values and trees are built once; changes produce copies |
| P2 | Reactive Flow | Tokens flow from a generator, one at a time |
| P3 | Adaptive Context | The caller picks the passes; clean trees are memoised; edits widen to statement boundaries |
| P4 | Protocol Agnostic | A grammar registry; bridges reach other packages through duck-typed objects |
| P5 | Continuous Observability | Every diagnostic carries its pass and code; every pass is timed and can be reported as an event |

---

## Compliance evidence

### P1 — Immutable State Transformation

| Component | Evidence |
|-----------|----------|
| Value objects | `final readonly class` (`ArfaConformanceTest`) |
| AST nodes | `final` classes whose children are `private readonly`; `withAttribute()` returns a copy |
| `NodeTraverser` | A replacement rebuilds its ancestors; the input tree is never changed (ADR-012) |
| `ParseResult` | Immutable; its `DiagnosticBag` belongs to that parse alone |
| `SymbolTable` | Mutable during one bind pass; each `bind()` builds a new one |
| Static state | None: lookup tables are typed class constants (ADR-012, `ArfaConformanceTest`) |

### P2 — Reactive Flow

| Component | Evidence |
|-----------|----------|
| `PhpLexer::tokens()` | A generator that yields one token at a time and keeps none |
| `PhpLexer::stream()` | Wraps the generator in a full-history `TokenCursor` for external consumers; `PhpParser` uses a forward-only window preserving the previous token, demanded lookahead and active marks |
| `KaririCodeDataFlowBridge::streamTokens()` | Yields from `tokens()`: a stream over a large file holds one token at a time |
| Memory of a parse | Source and AST remain linear in input size; the internal cursor retains only the previous token, demanded lookahead and active-mark range |

### P3 — Adaptive Context

| Component | Evidence |
|-----------|----------|
| `ParseConfig` | Binding, type checking, memoisation, recovery budget and optional ResourceLimits per parse |
| `ResourceBudget` | Shared token, observed-node, depth and recursion ceilings; cooperative monotonic deadline and cancellation; exhausted parse returns diagnostic 9626 and null AST (ADR-013) |
| `AstCache` | LRU (32 entries by default), O(1) eviction (GAP-7), keyed by the source text (ADR-012) |
| `IncrementalParser::expandToBoundary()` | Widens an edited region to the nearest `;`, `{`, `}` or newline; O(1) boundary map, hoisted `strlen()` (GAP-3, GAP-4). It re-parses nothing: an editor re-parses the region |

### P4 — Protocol Agnostic

| Component | Evidence |
|-----------|----------|
| `GrammarRegistry` | Runtime registration of `Grammar` implementations |
| `PhpGrammar` | Default implementation for PHP 8.4/8.5 targets; partial 8.5 conformance |
| `Contract\Grammar` | Interface contract; any grammar can be substituted |
| Budget-aware semantic contracts | Optional BudgetAwareBinder and BudgetAwareTypeChecker capabilities preserve legacy Binder and TypeChecker implementations (ADR-013) |
| Integration bridges | Cache, data flow and event dispatcher through duck-typed objects; `LspDiagnosticBridge` for LSP 3.17 clients. `src` imports only its own types, kariricode/contract and kariricode/exception (`ArfaConformanceTest`) |

### P5 — Continuous Observability

| Component | Evidence |
|-----------|----------|
| `Diagnostic::$pass` | Every diagnostic carries its `PassKind` and a code of 9500–9999 |
| `ParseResult::$passTimings` | Milliseconds per completed pass; Lex accumulates outer generator execution, Parse excludes it; nested interpolation belongs to Parse. Resource-aborted parses return no complete timings |
| `DiagnosticBag::forPass()`, `errors()` | O(1) bucket lookups (ADR-007, GAP-12) |
| `DefaultDiagnosticFormatter` | One line per diagnostic, the position printed once from the span |
| `LspDiagnosticBridge` | LSP diagnostics with UTF-8, UTF-16 or UTF-32 positions |
| `Event\PassCompleted` | One event per timed pass through `KaririCodeEventDispatcherBridge::emitResult()` |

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

SPEC-001 lists every code; ADR-011 records the block.

---

## Performance compliance

ARFA 1.3 does not specify numeric performance targets but requires that
performance-critical components are implemented with optimal asymptotic
complexity. The following table documents compliance at the algorithmic level.

| Component | Before 4.0 | 4.0 and later | Complexity delta |
|-----------|-------------|------|-----------------|
| `scanInlineHtml()` | `substr()` per char | `strpos()` 1 C call | O(h) alloc → O(1) alloc |
| `scanBlockComment()` | `substr()` per char | `strpos()` 1 C call | O(h) alloc → O(1) alloc |
| `scanInterpolatedStringFull()` | Closure alloc per string | Named method | O(s) alloc → O(0) alloc |
| `ExpressionParser::nud()/led()` | 11 IIFE closures | 11 named methods | O(1.6MB) → O(0) alloc |
| `BindingPower::left()/right()` | `empty()` per token | a typed class constant (ADR-012; a `$built` flag in 4.0) | fn-call → constant read |
| `AstCache` eviction | O(capacity) foreach | O(1) `array_key_first()` | O(n) → O(1) |
| `DiagnosticBag::forPass()` | O(d) `array_filter()` | O(1) bucket read | O(d) → O(1) |
| `DiagnosticBag::errors()` | O(d) `array_filter()` | O(1) bucket read | O(d) → O(1) |
| `Token::isOneOf()` | `in_array()` + new array | `foreach` | alloc + O(n) → O(n) |
| `expandToBoundary()` | `in_array()` + `strlen()` per char | `isset()` + hoisted `$len` | O(4k) → O(k) |

**Full catalogue:** SPEC-004 — *Parser Performance Optimisation Catalogue*

---

## Conformance level (ARFA 1.3 §6)

| Level | ARFA 1.3 definition | This component |
|---|---|---|
| 1 — Core | Synchronous pipeline, zero external dependencies, any PHP 8.4 runtime | ✅ declared (`extra.kariricode.arfa.level = 1`) |
| 2 — Reactive | Futures/Promises, non-blocking event loop (e.g. Revolt + Fibers), concurrent pipeline, non-blocking I/O drivers; the loop is a required dependency | not targeted: a parser has no I/O to overlap, and a loop dependency would break the zero-dependency goal |
| 3 — Full | Reactive plus worker mode for long-lived processes | not applicable |

Earlier revisions used a component-specific 1–4 scale ("five passes",
"subtree graft", "parallel passes") that is not the ARFA definition; it is
withdrawn. Pipeline completeness is a feature, not a level: all five passes
run in `PhpParser::parse()` (Optimize = AST memoisation, ADR-009).

## Spec V4.6.0 conformance

This matrix maps the executable subset in `tests/Conformance/ArfaConformanceTest.php`.
See [QD-V460](../quality/QD-V460-COMPLIANCE.md) for evidence and open checks. The errata of the earlier matrix map to these tests:

| Erratum | Rule | Status | Enforced by |
|---|---|---|---|
| E-001 | No `jsonSerialize()` | ✅ | `namesAndMethodsAvoidTheForbiddenPatterns` |
| E-002, E-040 | No property hooks on `readonly class`, no `readonly` repeated inside | ✅ | `readonlyClassesDeclareNoPropertyHooksPerErrataE040` |
| E-003 | Backed enums only with a documented external contract | ✅ `PositionEncoding` (LSP wire values), `PsCode` (kariricode/exception's code table) | `enumsArePureUnlessAnExternalContractNeedsABackingType` |
| E-004 | No `toArray()` / `fromArray()` | ✅ | `namesAndMethodsAvoidTheForbiddenPatterns` |
| E-005 | Documentation by substance, no padding | reviewed — 4.0.1 removed unsourced statistics from ADR-002 | — |
| E-006 | `final` on every concrete class | ✅ the abstract `Node` is the one extended base | `concreteClassesAreFinal` |
| E-007 | No property hooks with side effects | ✅ N/A — `src/` declares no hooks | — |
| E-008 | Section markers exactly 72 characters | ✅ in `src` and `tests` | `sectionMarkersAreSeventyTwoColumnsWide` |
| E-009 | Conformance level in `composer.json` | ✅ `extra.kariricode`: ARFA 1.3 level 1, ASVS 5.0 level 2, the Specification (4.11.0 in 5.1.0), `PS 9500–9999` | `composerDeclaresArfaAsvsAndSpecVersions` |
| E-010 | One class-like per file | ✅ | `everySourceFileIsStrictAndDeclaresExactlyOneNamedType` |
| E-011 | Semantic exception factories, no throw-site construction | ✅ | `exceptionsAreBuiltOnlyByTheirNamedConstructors` |
| E-012 | `declare(strict_types=1)` everywhere | ✅ | `everySourceFileIsStrictAndDeclaresExactlyOneNamedType` |

The same suite enforces the other Spec V4.6.0 rules: the five comment
criteria, typed constants, no mutable static state, `\z` anchors, named
arguments at call sites with three or more, interfaces as contracts, the
two-level inheritance limit, the error-code block and families, the
pinned supply chain and the canonical documentation layout.

## Quality gates

On 2026-12-01, [CI run 46691549462](https://github.com/KaririCode-PHP/parser/actions/runs/46691549462) passed both PHP 8.4 composite gates and PHP 8.5 lowest-dependency tests at main revision `4652de33285b50ed08a01013cd2a30ac557cae9e`. Each full suite passed 1,979 tests and 126,894 assertions. Normal Infection generated 12,753 mutants: 11,607 test kills, 1,010 escaped, 80 errors, 41 timeouts and 15 skipped; covered MSI was 92.07% (threshold 90%), mutation coverage 100%. Dependency Review and optional diagnostics were skipped on this push; this is not release certification. See the [P0 acceptance ledger](../quality/p0-acceptance-ledger.md).

### Historical baseline (2026-11-28, PHP 8.4.28)

| Gate | Result | Reproduce |
|---|---|---|
| Tests | 306 tests — unit 96, integration 181, conformance 29 — and 8,714 assertions | `composer test` |
| Static analysis | PHPStan level max on `src` and `tests` and Psalm level 1: 0 errors | `composer phpstan`, `composer psalm` |
| Coding standard and complexity | 0 of 184 files off PER-CS 3.0; 914 methods within the §13 budgets, 38 accepted breaches (`tools/complexity-baseline.json`) | `composer cs-check`, `composer complexity` |
| Mutation | 4,991 mutants, MSI 86.66 % (gate 80 %) | `composer mutation` |
| Real-world corpus | 6,514 / 6,514 files: no diagnostic, no `ErrorNode` (22.1 MB) | `php tools/quality/corpus-parse.php .kcode/vendor` |
| Semantic passes | 6,514 / 6,514 files: Bind + TypeCheck add no diagnostic | `php tools/quality/corpus-parse.php --semantic .kcode/vendor` |
| Structural differential | 0 files with node-count differences vs nikic/php-parser; 748 / 748 interpolated strings with identical parts | `php tools/quality/differential.php .kcode/vendor` |
| Semantic round-trip | 6,514 / 6,514: nikic AST of the original == nikic AST of our reprint | `php tools/quality/roundtrip.php .kcode/vendor` |
| Every construct | one of every PHP 8.4 construct parses through every pass, matches its recorded tree and reprints to the same nikic AST | `ConstructsOracleTest` |
| Error recovery | 1,200 invalid mutants (seeds 2718 and 20260929), 0 crashes: 100 % and 99.8 % detected; first error within ±1 line 93.5 % and 92.5 %; exactly one error 80.0 % and 79.3 % (nikic 72.5 % and 75.2 %) | `php tools/quality/recovery.php 600 <seed> .kcode/vendor` |
| Built-in coverage | curated list 70.5 % of function, 76.1 % of class, 33.6 % of constant references; 100 % with runtime reflection | `php tools/quality/builtin-coverage.php .kcode/vendor` |
| Optimize pass | 59.4 KB file: full parse 69 ms, cache hit 0.002 ms | `php tools/quality/optimize.php .kcode/vendor` |
| Precedence | 49 / 49 shapes equal to the Zend grammar | `PrecedenceConformanceTest` |
| Invalid code | 81 / 81 `php -l` rejections + 15 recovery regressions reported; 20 valid look-alikes stay clean | `InvalidSyntaxTest`, `RecoveryRegressionTest` |
| Interpolation | 9 / 9 oracle cases, decoded literals included | `InterpolationConformanceTest` |
| Property-hook rules | 12 / 12 accept/reject decisions equal to the PHP 8.4 compiler | `PropertyHookRulesTest` |

Corpus: every `*.php` under the root, excluding test and fixture
directories and files ≥ 60 KB (`tools/quality/bootstrap.php`). The 4.1.0
review of 2026-09-29 ran on this package's `vendor/` of the time (2,593
files, 8.6 MB, with PHPUnit and PHPStan installed there); since ADR-010 the
tools live in the toolchain, so the corpus is the toolchain's `vendor/`
(`.kcode/vendor`), 6,514 files, 22.1 MB. Its first run found four lexer and
printer defects that ADR-012 fixes; the round-trip comparison splits
grouped class constants and properties, which the tree keeps one per node,
and moves a group use's type to its items.

### Remaining limitations

- Resource ceilings are opt-in and cooperative, not hard elapsed-time, heap or RSS guarantees. Legacy semantic passes and individual native operations cannot be preempted. Source and AST memory still scale with the input (ADR-013).
- Forward-only cursor retention scales with demanded lookahead and live marks, not necessarily a fixed number of tokens.
- Error recovery is a lexical heuristic borrowing CPCT+'s acceptance criterion, not CPCT+. Its single-token probes add only 0.4–1.5 pp of declaration retention over panic mode, and on four of six seeds it reports slightly more error lines per file than nikic (ADR-002, Consequences).
- Invalid-code detection is high, not proven complete: the recovery benchmark still finds mutants accepted without an error.
- The runtime-reflection fallback of `BuiltinRegistry` knows only the extensions loaded in the analysing PHP; the curated list is the portable baseline (ADR-004). With a target, `new BuiltinRegistry($target)`, the built-ins php-src added or removed after PHP 8.4 follow the target instead (ADR-004 §4.5).
- Recovery mutants are synthetic single-token edits of library code, not recorded editing sessions.
- Input nested deeper than 1024 levels, or chaining more than 8192 operators on one path of an expression, is rejected with one error, 9625 (ADR-012).
- Throughput (≈ 0.8 MB/s here, with other jobs sharing the two CPUs) was measured in a shared sandbox; it is indicative, not a benchmark.

## Historical file inventory (2026-11-28; not current totals)

| Directory | Files | Lines |
|---|---|---|
| `src/Core/AST` | 2 | 140 |
| `src/Core/AST/Decl` | 19 | 1,632 |
| `src/Core/AST/Expr` | 34 | 2,123 |
| `src/Core/AST/Stmt` | 28 | 1,672 |
| `src/Attribute` | 1 | 33 |
| `src/Contract` | 8 | 260 |
| `src/Core/Diagnostic` | 3 | 304 |
| `src/Enum` | 11 | 661 |
| `src/Event` | 1 | 34 |
| `src/Exception` | 3 | 164 |
| `src/Core/Grammar` | 2 | 208 |
| `src/Integration` | 4 | 268 |
| `src/Core/Lexer` | 2 | 978 |
| `src/Core/Optimization` | 2 | 131 |
| `src/Core/Parser` | 2 | 1,653 |
| `src/Core/Parser/Pratt` | 3 | 1,577 |
| `src/Core/Parser/Recovery` | 2 | 271 |
| `src/Core/Semantic` | 3 | 452 |
| `src/Core/Semantic/Symbol` | 1 | 192 |
| `src/Core/Token` | 1 | 204 |
| `src/ValueObject` | 7 | 277 |
| `src/Core/Visitor` | 4 | 911 |
| **src total** | **143** | **14,145** |
| tests (PHP) | 33 | 3,566 |
| tests (snapshots) | 4 | 2,618 |
| tools | 10 | 914 |
| docs | 17 | 3,616 |
