# KaririCode\Parser

[![PHP 8.4+](https://img.shields.io/badge/PHP-8.4%2B-blue.svg)](https://www.php.net/releases/8.4/)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3_Level_1-orange)](docs/SPEC/SPEC-003-arfa13-compliance-matrix.md)
[![PHPStan](https://img.shields.io/badge/PHPStan-level_max-brightgreen)](phpstan.neon)
[![Psalm](https://img.shields.io/badge/Psalm-level_1-brightgreen)](psalm.xml)
[![Spec](https://img.shields.io/badge/KaririCode_Spec-V4.3.3-blue)](docs/quality/QD-V433-COMPLIANCE.md)

Error-tolerant PHP 8.4 parser with a Pratt TDOP expression engine, string
interpolation in the AST, PHP 8.4 property-hook validation and a round-trip
pretty printer. Its only runtime dependencies are interfaces and exception
bases: kariricode/contract and kariricode/exception.

## Why KaririCode\Parser

The reference PHP parser in userland is nikic/php-parser: an LALR(1) parser
generated from a grammar derived from PHP's own `zend_language_parser.y`.
It is the accuracy baseline, and this package is measured against it
(0 node-count differences, and 6,514 / 6,514 reprints with the same nikic AST, on a 6,514-file corpus). KaririCode\Parser targets
the IDE/linter side: it keeps parsing after errors (each failure becomes an
`ErrorNode` plus a 9500–9999 diagnostic), validates property-hook rules
without running the engine, memoises clean ASTs, reports per-pass timings
and speaks LSP position encodings.

## Installation

```bash
composer require kariricode/parser
```

## Quick Start

```php
use KaririCode\Parser\Diagnostic\DefaultDiagnosticFormatter;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Visitor\PrettyPrinter;

$source = '<?php class A { public int $x { get; } }';
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$result = $parser->parse($source, new ParseConfig(optimize: true));

$formatter = new DefaultDiagnosticFormatter();

foreach ($result->diagnostics->all() as $diagnostic) {
    echo $formatter->format($diagnostic, $source), "\n";
}
// Error[9814] Non-abstract property hook of '$x' must have a body at 1:33 (TypeCheck)

$lsp = (new LspDiagnosticBridge())->toLsp($result->diagnostics, $source, PositionEncoding::Utf16);
echo (new PrettyPrinter())->printFile($result->ast);
```

## Architecture

```
Source ─► Optimize? ─► Lex ─► Parse ─► Bind ─► TypeCheck ─► ParseResult
          (AST memo,    │       │        │         └─ hook rules 9810–9814
           ADR-009)     │       │        └─ SymbolTable, BuiltinRegistry (ADR-004)
                        │       └─ recursive descent + Pratt TDOP + string interpolation
                        └─ PhpLexer::tokens() generator, read through TokenCursor
```

Each pass is timed in `ParseResult::$passTimings`, and
`KaririCodeEventDispatcherBridge::emitResult()` reports it as an
`Event\PassCompleted`.

### File inventory

| Directory | Files | Lines |
|---|---|---|
| `src/AST` | 2 | 140 |
| `src/AST/Decl` | 19 | 1,632 |
| `src/AST/Expr` | 34 | 2,123 |
| `src/AST/Stmt` | 28 | 1,672 |
| `src/Attribute` | 1 | 33 |
| `src/Contract` | 8 | 260 |
| `src/Diagnostic` | 3 | 304 |
| `src/Enum` | 11 | 661 |
| `src/Event` | 1 | 34 |
| `src/Exception` | 3 | 164 |
| `src/Grammar` | 2 | 208 |
| `src/Integration` | 4 | 268 |
| `src/Lexer` | 2 | 978 |
| `src/Optimization` | 2 | 131 |
| `src/Parser` | 2 | 1,653 |
| `src/Parser/Pratt` | 3 | 1,577 |
| `src/Parser/Recovery` | 2 | 271 |
| `src/Semantic` | 3 | 452 |
| `src/Semantic/Symbol` | 1 | 192 |
| `src/Token` | 1 | 204 |
| `src/ValueObject` | 7 | 277 |
| `src/Visitor` | 4 | 911 |
| **src total** | **143** | **14,145** |
| tests (PHP) | 33 | 3,566 |
| tests (snapshots) | 4 | 2,618 |
| tools | 10 | 914 |
| docs | 17 | 3,616 |

### Verification

| Gate | Result | Reproduce |
|---|---|---|
| Tests | 306 tests — unit 96, integration 181, conformance 29 — and 8,714 assertions | `composer test` |
| Static analysis | PHPStan level max on `src` and `tests` and Psalm level 1: 0 errors | `composer phpstan`, `composer psalm` |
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
| Invalid code | 20 / 20 `php -l` rejections + 15 recovery regressions reported; 7 valid look-alikes stay clean | `InvalidSyntaxTest`, `RecoveryRegressionTest` |
| Interpolation | 9 / 9 oracle cases, decoded literals included | `InterpolationConformanceTest` |
| Property-hook rules | 12 / 12 accept/reject decisions equal to the PHP 8.4 compiler | `PropertyHookRulesTest` |

`composer check` runs the gates, `composer quality` every corpus
measurement; `nikic/php-parser` is a dev-only oracle, never a runtime
dependency. SPEC-003 and `docs/quality/QD-V433-COMPLIANCE.md` record the
measurements.

The regular PHPUnit integration suite also includes deterministic generated expression structure comparisons against nikic/php-parser, oracle round-trip checks, seeded malformed-input mutations, diagnostic determinism and parser reuse, and bounded adversarial families. Seeds and case indices are reported for reproduction. These are bounded regression tests, not exhaustive grammar coverage or a process-isolated fuzzing engine.

**Isolated fuzzing (Linux):** `composer fuzz-isolated` runs 105 independent cases per seed (nine adversarial families and 96 mutations), using GNU timeout (2 s plus 1 s kill grace), PHP memory_limit (64 MiB), and prlimit (512 MiB virtual address space, 1 MiB maximum per output file). The harness verifies its timeout, PHP heap and OS resource limits before executing cases; failing inputs are saved as binary data plus JSON metadata in `build/parser-fuzz/` and uploaded by CI. Reproduce with `php tools/quality/fuzz-isolated.php 2718 96`, or pipe a saved input to `php -d memory_limit=64M tools/quality/fuzz-worker.php` inside equivalent external limits. The worker only parses input; it never evaluates PHP source. This is process isolation for tests, not a production sandbox or a physical-memory/RSS guarantee.

The parser's outer token cursor now uses a forward-only sliding window: the previous token, demanded lookahead and tokens pinned by active marks are retained. Public `PhpLexer::stream()` and `TokenCursor::fromTokens()` keep their full-history behavior; opt in directly with `new TokenCursor(generator: $tokens, retainHistory: false)`. This reduces token retention, not source or AST memory. Run `php tools/quality/streaming-memory.php history 50000`, `php tools/quality/streaming-memory.php window 50000` and `php tools/quality/streaming-memory.php parse 50000` in separate processes to measure PHP heap peaks and elapsed time. CI publishes JSON measurements and checks cursor token equivalence, retention and lower peak heap usage; Linux runs also report peak process RSS via getrusage (including startup); the heap regression gate is separate from RSS.

CI dependency review requires the repository's dependency graph and applicable GitHub security features to be enabled. Composer's locked dependency audits remain independent of this prerequisite.

Remaining limitations:

- Opt-in `ParseConfig(limits: new ResourceLimits())` rejects oversized sources before lexing, caps outer and interpolation tokens, and checks observed AST construction nodes and subtree depth at Pratt/statement/type checkpoints and before semantic passes. A rejected parse returns a null AST and diagnostic 9626. Temporary observed nodes count towards the work ceiling; shared parser recursion is bounded; optional `maxDurationMs` and `isCancelled` are cooperative checks at entry, token, parser, AST and semantic-pass boundaries, not hard real-time or heap limits. The native NameBinder and PhpTypeChecker checkpoint each visited node; custom passes can opt in via BudgetAwareBinder and BudgetAwareTypeChecker. Long individual native string/regex operations, individual semantic rule evaluations and legacy injected passes cannot be interrupted until they return; some wide composite nodes are inspected only after construction. Memoization is bypassed when limits are enabled.

- `PrettyPrinter(strict: true)` rejects unsupported/error nodes that it encounters; tolerant mode remains the compatibility default. Modified interpolations are rebuilt from their AST parts, and unsupported rewrites fail explicitly.

- `IncrementalParser` only estimates textual change boundaries. It does not implement subtree reuse or incremental parsing.
- Semantic validation is limited to the implemented property-hook rules; the binder is not a full semantic index.

- Error recovery is a lexical heuristic borrowing CPCT+'s acceptance criterion, not CPCT+. Its single-token probes add only 0.4–1.5 pp of declaration retention over panic mode, and on four of six seeds it reports slightly more error lines per file than nikic (ADR-002, Consequences).
- Invalid-code detection is high, not proven complete: the recovery benchmark still finds mutants accepted without an error.
- The runtime-reflection fallback of `BuiltinRegistry` knows only the extensions loaded in the analysing PHP; the curated list is the portable baseline (ADR-004).
- Recovery mutants are synthetic single-token edits of library code, not recorded editing sessions.
- Input nested deeper than 1024 levels is rejected with one error, 9625 (ADR-012).

## Pratt TDOP Expression Engine

ADR-001. One binding-power table mirrors the Zend grammar for PHP 8: `.`
below `+`/`-` and `<<`/`>>`, `!` below `instanceof`, `~`/casts/`@` above it,
and an assignment binds to the nearest variable. Nested ternaries (9620),
chained non-associative comparisons (9622), empty array elements outside
destructuring (9623) and non-assignable targets (9624) are reported where
PHP rejects them; nesting deeper than 1024 levels is one error (9625)
instead of a stack that hostile input could exhaust. Double-quoted strings,
heredocs and backticks are split into decoded literal parts and embedded
expressions (`InterpolatedStringNode`).

## Error Recovery

ADR-002. A lexical heuristic borrowing CPCT+'s acceptance criterion
(N_shifts = 3) — not the CPCT+ algorithm. Measured on 3,600 single-token mutants of real files (6 seeds, 0 crashes):
99.8 % detected on the two holdout seeds (100 % on the four development
seeds) and the first error within one line of the edit in 94–97 % of files
(`tools/quality/recovery.php`, ADR-002, Consequences).

## PHP 8.4 Property Hooks

ADR-003, SPEC-002. `PropertyNode`/`PropertyHookNode` with `&get`, typed
`set`, short and block bodies, abstract hooks, asymmetric visibility and
hooked promotion. Virtual vs backed follows the RFC. Rules 9810–9813 are
checked against the PHP 8.4 compiler in `PropertyHookRulesTest`.

## Error Codes

Block 9500–9999 of the ecosystem registry, prefix PS (SPEC-001, ADR-011):

| Sub-range | Pass |
|---|---|
| 9500–9599 | Lexer |
| 9600–9699 | Parser / syntax |
| 9700–9799 | Binder (9700 reserved) |
| 9800–9899 | TypeChecker |
| 9900–9989 | Grammar / plugins |
| 9990–9999 | Pipeline exceptions |

Syntax and semantic errors are diagnostics with these codes. The package
throws only for a parser set up wrongly: `ConfigurationException`, which
implements the marker `ParserException`, carries a `PsCode` case — 9900 for
a grammar registered twice, 9990 for an expression parser without its
statement context — and starts its message with `[PS_<code>]`.

## Ecosystem Position

| Integration | Bridge | Contract |
|---|---|---|
| kariricode/cache, any PSR-16 cache | `KaririCodeCacheBridge` | duck-typed `get`/`set`; versioned keys `parser.<sha224>` |
| kariricode/data-flow | `KaririCodeDataFlowBridge` | generator token stream, one token held at a time |
| kariricode/event-dispatcher, any PSR-14 dispatcher | `KaririCodeEventDispatcherBridge` | duck-typed `dispatch`; `Event\PassCompleted` per pass |
| LSP clients | `LspDiagnosticBridge` | LSP 3.17 diagnostics, UTF-8/16/32 positions |
| kariricode/observability | — | per-pass timings in `ParseResult` |

## Performance

Indicative, measured in a shared sandbox: the 6,514-file corpus (22.1 MB) parses at ≈ 0.8 MB/s in one process, with other jobs sharing the two CPUs. With `optimize: true`,
re-parsing an unchanged source costs one cache lookup (ADR-009, ADR-012).
The design optimisations of SPEC-004 were not re-benchmarked.

## Documentation

| Document | Topic |
|---|---|
| [ADR-001](docs/ADR/ADR-001-pratt-tdop-expression-engine.md) | Pratt TDOP engine and PHP 8 precedence |
| [ADR-002](docs/ADR/ADR-002-error-recovery-cpct-plus.md) | Error recovery and its measurement |
| [ADR-003](docs/ADR/ADR-003-php84-property-hooks.md) | Property hooks AST |
| [ADR-004](docs/ADR/ADR-004-builtin-registry-strategy.md) | Built-in registry and measured coverage |
| [ADR-005](docs/ADR/ADR-005-lexer-hotpath-optimisations.md) | Lexer hot path |
| [ADR-006](docs/ADR/ADR-006-pratt-engine-iife-elimination.md) | IIFE elimination |
| [ADR-007](docs/ADR/ADR-007-diagnosticbag-o1-bucket-architecture.md) | DiagnosticBag buckets |
| [ADR-008](docs/ADR/ADR-008-incremental-pipeline-o1-structures.md) | Incremental structures |
| [ADR-009](docs/ADR/ADR-009-optimize-pass-ast-memoization.md) | Optimize pass |
| [ADR-010](docs/ADR/ADR-010-toolchain-through-kcode.md) | Quality gates through KaririCode Devkit |
| [ADR-011](docs/ADR/ADR-011-codes-and-exceptions.md) | Block 9500–9999 and the exception families |
| [ADR-012](docs/ADR/ADR-012-corrections-before-the-first-release.md) | Corrections before the first release |
| [SPEC-001](docs/SPEC/SPEC-001-error-code-ranges.md) | Error codes |
| [SPEC-002](docs/SPEC/SPEC-002-php84-property-hooks-grammar.md) | Property hooks grammar |
| [SPEC-003](docs/SPEC/SPEC-003-arfa13-compliance-matrix.md) | ARFA 1.3 matrix and quality gates |
| [SPEC-004](docs/SPEC/SPEC-004-performance-optimisation-catalogue.md) | Performance catalogue |
| [QD-V433](docs/quality/QD-V433-COMPLIANCE.md) | Spec V4.3.3 quality record |
| [SECURITY](SECURITY.md) | Threat model, ASVS 5.0, supply chain |
| [CONTRIBUTING](CONTRIBUTING.md) | Development with kcode and the gates |

## License

MIT © 2025-2026 Walmir Silva
