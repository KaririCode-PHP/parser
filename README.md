# KaririCode\Parser

[![PHP 8.4+](https://img.shields.io/badge/PHP-8.4%2B-blue.svg)](https://www.php.net/releases/8.4/)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)
[![ARFA 1.3](https://img.shields.io/badge/ARFA-1.3-purple.svg)](docs/SPEC/SPEC-003-arfa13-compliance-matrix.md)
[![PHPStan level 9](https://img.shields.io/badge/PHPStan-level%209-brightgreen.svg)](phpstan.neon)

Error-tolerant PHP 8.4 parser with a Pratt TDOP expression engine, string
interpolation in the AST, PHP 8.4 property-hook validation, a round-trip
pretty printer and zero runtime dependencies.

## Why KaririCode\Parser

The reference PHP parser in userland is nikic/php-parser: an LALR(1) parser
generated from a grammar derived from PHP's own `zend_language_parser.y`.
It is the accuracy baseline, and this package is measured against it
(0 node-count differences on a 2,593-file corpus). KaririCode\Parser targets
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
                        └─ generator-backed TokenCursor
```

### File inventory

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

### Verification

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

`composer quality` runs every corpus measurement; `nikic/php-parser` is a
dev-only oracle, never a runtime dependency.

Remaining limitations:

- Error recovery is a lexical heuristic borrowing CPCT+'s acceptance criterion, not CPCT+. Its single-token probes add only 0.4–1.5 pp of declaration retention over panic mode, and on four of six seeds it reports slightly more error lines per file than nikic (ADR-002 §7).
- 2 of 1,200 holdout mutants are still accepted without an error: invalid-code detection is high, not proven complete.
- The runtime-reflection fallback of `BuiltinRegistry` knows only the extensions loaded in the analysing PHP; the curated list is the portable baseline (ADR-004).
- Recovery mutants are synthetic single-token edits of library code, not recorded editing sessions.
- Throughput (≈ 1.7 MB/s here) was measured in the review sandbox; it is indicative, not a benchmark.

## Pratt TDOP Expression Engine

ADR-001. One binding-power table mirrors the Zend grammar for PHP 8: `.`
below `+`/`-` and `<<`/`>>`, `!` below `instanceof`, `~`/casts/`@` above it,
and an assignment binds to the nearest variable. Nested ternaries (9620),
chained non-associative comparisons (9622), empty array elements outside
destructuring (9623) and non-assignable targets (9624) are reported where
PHP rejects them. Double-quoted strings, heredocs and backticks are split
into decoded literal parts and embedded expressions (`InterpolatedStringNode`).

## Error Recovery

ADR-002. A lexical heuristic borrowing CPCT+'s acceptance criterion
(N_shifts = 3) — not the CPCT+ algorithm. Measured on 3,600 single-token mutants of real files (6 seeds, 0 crashes):
99.8 % detected on the two holdout seeds (100 % on the four development
seeds) and the first error within one line of the edit in 94–97 % of files
(`tools/quality/recovery.php`, ADR-002 §7).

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
| kariricode/cache | `KaririCodeCacheBridge` | duck-typed `get`/`set` |
| kariricode/data-flow | `KaririCodeDataFlowBridge` | generator token stream |
| kariricode/event-dispatcher | `KaririCodeEventDispatcherBridge` | duck-typed `dispatch` |
| LSP clients | `LspDiagnosticBridge` | LSP 3.17 diagnostics, UTF-8/16/32 positions |
| kariricode/observability | — | per-pass timings in `ParseResult` |

## Performance

Indicative, measured in the review sandbox: the 2,593-file corpus (8.6 MB)
parses at ≈ 1.7 MB/s in one process. With `optimize: true`, re-parsing an
unchanged source costs one xxh3 hash and a cache lookup (ADR-009). The
design optimisations of SPEC-004 were not re-benchmarked.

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
| [SPEC-001](docs/SPEC/SPEC-001-error-code-ranges.md) | Error codes |
| [SPEC-002](docs/SPEC/SPEC-002-php84-property-hooks-grammar.md) | Property hooks grammar |
| [SPEC-003](docs/SPEC/SPEC-003-arfa13-compliance-matrix.md) | ARFA 1.3 matrix and quality gates |
| [SPEC-004](docs/SPEC/SPEC-004-performance-optimisation-catalogue.md) | Performance catalogue |

## License

MIT © 2025-2026 Walmir Silva
