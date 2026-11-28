# Changelog

All notable changes to `kariricode/parser` will be documented in this file.

## [4.1.0] — 2026-09-29

Closes the known limitations of 4.0.1. Every figure is reproducible with
`composer quality` (tools/quality/).

### Breaking
- `LspDiagnosticBridge::toLsp()` takes the source text and a `PositionEncoding` (default UTF-16, LSP 3.17 `PositionEncodingKind`); it emitted byte offsets as LSP characters.

### Added
- String interpolation in the AST: `InterpolatedStringNode` (`NodeKind::Interpolation`) with decoded literal parts and embedded expressions for `"…"`, heredoc (flexible indentation) and backticks, following the Zend scanner (simple, offset, property, curly and dollar-brace syntax). `PhpLexer::fragment()` lexes `{$expr}` in PHP mode.
- `StaticVariableNode` for the items of `static $a = 1, $b;`.
- Optimize pass (ADR-009): with `ParseConfig(optimize: true)` syntactically clean ASTs are memoised by source; Lex/Parse are skipped on a hit, Bind/TypeCheck still run. `PhpParser` accepts an `AstCache`.
- `PositionEncoding` enum (`utf-8`, `utf-16`, `utf-32`).
- `BuiltinRegistry::has($name, includeRuntime: true)`: reflection fallback for internal symbols of the running PHP.
- Diagnostics 9123 (empty array element outside destructuring) and 9124 (invalid assignment target).
- `tools/quality/`: corpus-parse, differential, roundtrip, recovery (mutation benchmark), builtin-coverage; composer script `quality`; `nikic/php-parser` in `require-dev`, used only as oracle.
- Tests: 190 tests / 576 assertions (was 147 / 454).

### Fixed
- Invalid code accepted without any error: 5.3 % of single-token mutants (seed 20260929). Names were consumed without validation (function, method and class names, aliases and group-use items, `declare` keys, type atoms, the `class` keyword after modifiers, class-constant names; a trailing comma in `declare()`); also `;` in class bodies, properties without a modifier, `namespace ;`, assignment to non-assignable expressions and empty array elements outside destructuring. Now 100 % detected on the four development seeds and 99.8 % (1,198 / 1,200) on two untouched holdout seeds, with no new false positive on the corpus.
- `BuiltinRegistry::has()`/`kind()` answered `false` for every symbol unless a `NameBinder` had been constructed first.
- The registry holds 293 symbols, not "~500" (4.0.0 entry below and ADR-004 corrected).

### Changed
- `StaticVarNode` items are `StaticVariableNode`s (were `AssignNode`/`VariableNode`).
- Interpolating strings are `InterpolatedStringNode`s; backtick literals always are (nikic `ShellExec`).
- SPEC-003 uses the canonical ARFA 1.3 §6 levels (Core / Reactive / Full); the declared level stays 1.
- Docs: ADR-002 §7 (measured recovery), ADR-004 §2, §4.4, §5 (measurement replaces the unverifiable Packagist statistic), ADR-009 (new), SPEC-001, SPEC-003, README.

## [4.0.1] — 2026-09-29

Review with real execution: PHP 8.4.12, PHPUnit 11.5, PHPStan 2 (level 9),
nikic/php-parser as reference oracle, 2,703 real PHP files.

### Fixed
- `PhpLexer.php` did not compile: `// Close tag ?>` ended PHP mode, so no code path of 4.0.0 could run.
- `DiagnosticBag` was never handed to `TokenCursor`; `expect()` never reported.
- `PhpTypeChecker` called the non-existent `PropertyNode::markVirtual()`.
- 13 of 17 declaration node classes were never constructed. Interfaces, traits, enums, enum cases, methods, properties with hooks, parameters, types, attributes, class constants and trait uses are now parsed into their nodes.
- Precedence vs PHP 8: `.` below `+`/`-` and `<<`/`>>`; postfix `++`/`--`; `!` below `instanceof`, `~`/casts/`@` above it; assignment binds to the nearest variable (`!$a = f()`); chained `instanceof` accepted.
- Lexer: casts, flexible heredoc/nowdoc, `#` comments, `#[` attributes, backticks, UTF-8 identifiers, `die`, column tracking after multi-line strings.
- Hook rules: 9310 only for backed properties; interface properties no longer flagged 9314; 9312 (conservative) and 9313 (warning) implemented.
- `PrettyPrinter` changed program meaning: dropped source parentheses, printed `($this->cb)()` as a method call, lost dynamic member names.
- Cascade window counted diagnostics as well as tokens; it now counts consumed tokens only.
- `ErrorRecovery`: N_shifts = 3 (Corchuelo et al.), probes read ahead with `peek()`.
- E-011 (throw-site construction in `GrammarRegistry`) and E-008 (17 section markers).
- Removed a stray `{src/{Contract,…}` directory and a `suggest` entry for a non-existent ClassDiscoveryBridge.

### Added
- Statements: alternative syntax (`endif`, `endforeach`, …), `else if`, labels, namespace `const`, `use function`/`use const`, group use, comma lists in `for`, multi-catch.
- Expressions: closures and arrow functions with real parameters and bodies, `static fn`, anonymous classes (incl. `readonly`), dynamic member names, `@`, reference `&`, named arguments, spread, first-class callable `f(...)`.
- Diagnostics 9120 (nested ternary) and 9122 (chained non-associative operator).
- Tests: 147 tests / 454 assertions (was 31): oracle-verified precedence, invalid syntax, hook rules vs the PHP compiler, round-trip idempotence, executable ARFA errata.
- `phpstan.neon` (level 9); composer scripts `test`, `test-conformance`, `analyse`, `check`.

### Changed
- `ForStmtNode` clauses are lists; `ExitNode` operand is optional; `ArrayLiteralNode` items may be `null` (skipped slots); `ParamNode` and `ClassConstantNode` carry attribute groups, `ParamNode` a write visibility; `ClassNode::children()` includes `extends`.
- `NameBinder::isKnownSymbol()` is public API; 9121 and 9200 are reserved and not emitted.
- Docs: ADR-001 (precedence), ADR-002 (ECOOP 2020, N_shifts = 3, unsourced statistics removed), SPEC-001, SPEC-003, README.

## [4.0.0] — 2026-03-08

### Added
- 5-pass ARFA 1.3 pipeline: Lex → Parse → Bind → TypeCheck → Optimize
- Pratt TDOP expression engine with 17 PHP precedence levels (ADR-001)
- CPCT+-inspired 3-phase error recovery: insert/delete/replace probes (ADR-002)
- Full PHP 8.4 property hooks grammar: get/&get/set, private(set), interface properties (ADR-003, SPEC-002)
- Built-in symbol registry with Tier-1 curated subset (293 symbols; "~500" in the original entry was wrong — see 4.1.0) (ADR-004)
- Generator-backed streaming lexer with O(1) memory (SPEC-003 §P2)
- Incremental parser with boundary expansion (SPEC-003 §P3)
- DiagnosticBag O(1) per-pass bucket architecture (ADR-007)
- TokenBuffer circular ring buffer for CPCT+ probes (ADR-008)
- AstCache with xxh3 hashing and O(1) LRU eviction
- 76 AST node types: 32 Expr + 25 Stmt + 17 Decl + 2 base
- NodeTraverser, NodeDumper, PrettyPrinter visitor infrastructure
- 4 ecosystem bridges: Cache, DataFlow, EventDispatcher, LSP
- Error code range 9000–9999 with per-pass sub-ranges (SPEC-001)
- GrammarRegistry for extensible grammar plugins (SPEC-003 §P4)
- Per-pass timing in ParseResult for observability (SPEC-003 §P5)

### Breaking
- Requires PHP 8.4+ (property hooks, asymmetric visibility, typed constants)
- New namespace: `KaririCode\Parser` (supersedes V3.1 structure)
