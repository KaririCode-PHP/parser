# KaririCode Parser

[![CI](https://github.com/KaririCode-PHP/parser/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/parser/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/parser)](https://packagist.org/packages/kariricode/parser)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%202-blue)](SECURITY.md)

Error-tolerant parser for PHP 8.4, 8.5 and 8.6, written in PHP, with a round-trip printer and LSP diagnostics.

Error-tolerant parser for PHP 8.4, 8.5 and 8.6, written in PHP: a Pratt
TDOP expression engine, string interpolation and comments in the AST,
compile-time checks by target version, a round-trip pretty printer and LSP
diagnostics. Its only runtime dependencies are interfaces and exception
bases: kariricode/contract and kariricode/exception.

## Contents

- [Overview](#overview)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Resource limits and cancellation](#resource-limits-and-cancellation)
- [Comments and doc comments](#comments-and-doc-comments)
- [Pratt TDOP expression engine](#pratt-tdop-expression-engine)
- [PHP 8.5](#php-85)
- [PHP 8.6](#php-86)
- [Class linking](#class-linking)
- [Compatibility](#compatibility)
- [Error recovery](#error-recovery)
- [PHP 8.4 property hooks](#php-84-property-hooks)
- [Performance](#performance)
- [Experimental analysis engine](#experimental-analysis-engine)
- [Architecture](#architecture)
- [Ecosystem](#ecosystem)
- [Errors](#errors)
- [Conformance](#conformance)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

A reference PHP parser in userland is nikic/php-parser, generated from a grammar derived from PHP's own `zend_language_parser.y`.
The historical corpus comparison below recorded 0 node-count differences and
6,514 / 6,514 equivalent nikic AST reprints; it is not a current full grammar
certification. KaririCode\Parser targets
the IDE/linter side: it keeps parsing after errors (each failure becomes an
`ErrorNode` plus a 9500–9999 diagnostic), validates property-hook rules
without running the engine, memoises clean ASTs, reports per-pass timings
and speaks LSP position encodings.

## Requirements

Requires PHP 8.4 or later. With `ext-tokenizer` (present in most builds)
sources of up to 64 KiB are lexed through the engine (ADR-014); without it
the parser uses its own lexer.

## Installation

```bash
composer require kariricode/parser
```

## Usage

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
if ($result->ast !== null) {
    echo (new PrettyPrinter())->printFile($result->ast);
}
```

## Resource limits and cancellation

Limits are opt-in. Enable them explicitly when parsing untrusted input.

```php
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;

$limits = new ResourceLimits(
    maxSourceBytes: 1048576,
    maxTokens: 100000,
    maxNodes: 100000,
    maxTreeDepth: 256,
    maxRecursionDepth: 256,
    maxDurationMs: 500,
);
$result = (new PhpParser())->parse($source, new ParseConfig(limits: $limits));
// On resource exhaustion, ast is null and diagnostic 9626 is recorded.
```

| Limit | Default when enabled |
|---|---|
| Raw source bytes | 16 MiB |
| Shared lexer tokens (excluding EOF) | 500,000 |
| Observed AST construction nodes | 500,000 |
| AST depth (root = 1) | 1,024 |
| Shared parser recursion | 1,024 |
| Elapsed milliseconds | No deadline |
| Cancellation | No probe |

Set `isCancelled` to a non-throwing closure returning a boolean.
Native semantic passes participate; custom passes may implement
`BudgetAwareBinder` or `BudgetAwareTypeChecker`. Limits bypass memoisation.
Use one parser instance per concurrent request; reentrant calls are rejected.
For hard limits, isolate untrusted parsing in a host-controlled process.

## Comments and doc comments

Statements, class members, enum cases, parameters, property hooks and
switch cases keep the comments written before them, and those between
their attribute groups and their first keyword. The printer writes them
back.

```php
use KaririCode\Parser\AST\Stmt\BlockNode;

$ast = (new PhpParser())->parse("<?php\n/** @return int */\nfunction f() { return 1; }")->ast;

if ($ast instanceof BlockNode) {
    echo $ast->statements()[0]->docComment()?->text; // /** @return int */
}
```

`Node::comments()` lists them in source order; `docComment()` is the last
doc comment among them, as in nikic/php-parser. A parameter also keeps
the comments between its parts and after it, up to the comma, so its
`docComment()` is the one PHP 8.6's `ReflectionParameter::getDocComment()`
gives. Comments inside expressions, before `else`, `catch` and
`finally`, and before a closing brace or the end of the file are not
attached yet (ADR-015).

## Pratt TDOP expression engine

ADR-001. One binding-power table mirrors the Zend grammar for PHP 8: `.`
below `+`/`-` and `<<`/`>>`, `!` below `instanceof`, `~`/casts/`@` above it,
and an assignment binds to the nearest variable. Nested ternaries (9620),
chained non-associative comparisons (9622), empty array elements outside
destructuring (9623) and non-assignable targets (9624) are reported where
PHP rejects them; nesting deeper than 1024 levels, or a chain of more than
8192 operators, is one error (9625) instead of a tree whose release would
exhaust the C stack. Double-quoted strings,
heredocs and backticks are split into decoded literal parts and embedded
expressions (`InterpolatedStringNode`).

## PHP 8.5

The PHP 8.5 grammar extension adds the pipe operator, statement/for-clause
`(void)` casts, the new argument-list form of `clone()` and attributes on
global constants (`#[A] const X = 1;`, one constant per statement, 9632
otherwise). These constructs are represented by the existing BinaryNode,
CastNode, FunctionCallNode and ConstNode types. Legacy unary clone remains distinct from a clone call, including
the single-argument trailing-comma form. The printer preserves that distinction.

Regression tests compare round trips with nikic/php-parser and check
invalid void contexts. The grammar follows Zend's PHP-8.5 parser:
https://github.com/php/php-src/blob/PHP-8.5/Zend/zend_language_parser.y.
With the native `PhpTypeChecker` enabled (and a binder injected), the
semantic pass additionally validates constant-expression closure, callable
and cast restrictions in constant declarations, property/parameter defaults
and attribute arguments. Static closures without captures are accepted;
arrow functions and dynamic/instance callables in these contexts are
diagnosed with code 9815. Object casts are rejected in class constant and
property defaults but allowed in parameter defaults. Closure bodies are
runtime expressions, not part of initializer evaluation. These targeted
checks are not a complete Zend compile-time evaluator.

Final constructor property promotion is retained by the AST and printer.
The native type checker checks explicit final promotion restrictions and
NoDiscard declarations (9816–9817). It warns about discarded results (9818)
for unambiguous direct calls to annotated, unconditional same-file functions.
Both namespace styles, class and function imports (including grouped imports),
fully qualified and namespace-relative names are supported. Imports apply in
source order and reset per namespace section. Runtime global fallback, external
functions and conditional declarations are not inferred.
Public concrete methods on unconditional named classes in the same file are
also checked for explicit class static calls and calls on freshly constructed
instances, including known inherited methods. Overrides without NoDiscard stop
inheritance lookup; unresolved trait composition, non-public methods, dynamic
receivers and external inheritance are not inferred. Lexical self and parent
resolve to the known class or its declared parent; static and $this resolve
only in final classes (and $this only in instance methods). Rebindable closures,
nested declarations and property hooks do not inherit these receiver facts.
Local object inference now follows simple named-class construction and plain
variable copies within a single statement list. One exact receiver fact is
retained at a time; calls, unknown assignments, labels, branch and scope
boundaries discard it. This deliberately bounded analysis does not model
arbitrary aliases, destructor side effects, or general control-flow joins.

Use `new ParseConfig(targetVersion: PhpVersion::Php84)` with
`KaririCode\\Parser\\Enum\\PhpVersion` to reject the implemented PHP 8.5
features with diagnostic 9631, independently of the host PHP version or
AST cache. The default target is Php86. The grammar reports `8.4-8.6`, matching these
explicit targets rather than claiming complete legacy PHP 5 compatibility. NoDiscard is inert in the native
semantic pass for Php84. The compatibility gate is AST-based, not a
separate legacy lexer, and does not reproduce every older-language
interpretation (including the old parenthesized constant `void`).

The `ZendPhpVersionTest` suite compares 37 targeted snippets with the
native `php -n -l` compiler in both PHP 8.4 and PHP 8.5 CI jobs, using
explicit expected acceptance for each version. The conformance corpus
([docs/quality/conformance.md](docs/quality/conformance.md)) compiles
php-src's tests and the 100 most popular Packagist packages with Zend 8.4,
8.5 and 8.6 and compares the parser's verdict for each target; it lists the
compile-time checks the parser does not make yet, so this is not a complete
conformance claim.

## PHP 8.6

The default target, Php86, accepts what PHP 8.6 adds to the language;
Php84 and Php85 reject it with diagnostic 9631. Pass
`targetVersion: PhpVersion::Php85` to check code for PHP 8.5, as the default
did before. The target was reviewed by differential execution against Zend
8.4, 8.5 and 8.6, nikic/php-parser, PHPStan's stubs, phpstorm-stubs and
Psalm ([docs/quality/php86-review.md](docs/quality/php86-review.md)).

- Partial function application (`f(1, ?)`, `f(...)` with arguments,
  `clone(?)`), readonly property defaults, `#[\Override]` on class
  constants and enum cases.
- Property writes on objects held in constants (`CONFIG->debug = true`)
  and writes through the result of a pipe (`(1 |> f(...))->p ??= 2`),
  within the write rules below.
- Parameter doc comments, as reflection binds them.

Writes are checked as PHP's compiler checks them, on every target:
assignment, compound assignment and `??=` targets, `++`/`--`, unset,
foreach keys and values, destructuring lists, `&` operands, appends,
closure uses, `global`, `static` and `isset()` (ADR-016). Zend 8.4, 8.5
and 8.6 agree with each target on the 927 sources of
`tests/Fixtures/write-context-cases.php`.

Compile-time deprecations come as warnings (code 9630) for the target
versions that have them: on 8.6, returns from `finally`, values returned
from or yielded in constructors and destructors, nullable `__debugInfo()`
return types, the names `readonly`, `let` and `is` (declared, imported or
as type names), class constants and enum cases called `namespace`; from
8.5, backticks, non-canonical casts and `case X;`; from 8.4 and earlier,
implicitly nullable and required-after-optional parameters, `_` as a class
or type name, by-reference returns from void functions and `${}`
interpolation.

```php
$result = (new PhpParser())->parse('<?php $x = (integer) $y;', new ParseConfig(targetVersion: PhpVersion::Php86));

$result->hasErrors();                       // false
$result->diagnostics->all()[0]->message;    // Non-canonical cast (integer) is deprecated, use the (int) cast instead
```

`docs/quality/php86-readiness.md` lists the PHP 8.6 changes, what the
parser does with each and what remains.

## Class linking

Zend links a class while it compiles the file when nothing the class needs
is missing: no interface (a `__toString()` method adds `Stringable`), no
trait and, for a class that extends another, a declaration at the top
level whose parent is already linked — a class of PHP itself, or one
declared before it in the file and linked the same way. What that
linking rejects, `php -l` rejects, and so does `PhpTypeChecker`, with
Zend's message (9819): incompatible methods, properties, constants and
hooks, final members, abstract members left, `#[\Override]` without a
parent member, and what Zend checks on a method or a property as it
declares it in such a class. An override of a method of PHP whose return type is
tentative is deprecated (9630) unless `#[\ReturnTypeWillChange]` marks it.
A class Zend links at run time is not checked, as `php -l` does not check
it (ADR-018).

```php
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$result = $parser->parse('<?php class A { function f(int $x) {} } class B extends A { function f(string $x) {} }');

$result->diagnostics->all()[0]->message;    // Declaration of B::f(string $x) must be compatible with A::f(int $x)
```

The classes of PHP are those of the extensions every build has (Core,
date, hash, json, pcre, random, Reflection, SPL, standard and, from 8.5,
uri), as php-src 8.4.28, 8.5.13 and 8.6.0 declare them; a class that
extends a class of another extension is linked at run time.

## Compatibility

Releases follow Semantic Versioning for the types tagged `@api`: the
entry points (`PhpParser`, `ParseConfig`, `ParseResult`), the AST, the
visitors and the printer, the diagnostics and their codes, the contracts
and the bridges. Types tagged `@experimental` — the analysis engine of
`KaririCode\Parser\Semantic`, documented in
[docs/experimental-analysis.md](docs/experimental-analysis.md) — are
public but may change in a minor release; `@internal` ones may change in
any. Messages follow Zend's wording, and a minor release may report more
of the code Zend rejects, never code it compiles. Deprecations are
announced in a minor and removed in the next major
([ADR-019](docs/ADR/ADR-019-public-api-and-compatibility.md)).
[UPGRADING.md](UPGRADING.md) lists what to change from one release to
the next.

## Error recovery

ADR-002. A lexical heuristic borrowing CPCT+'s acceptance criterion
(N_shifts = 3) — not the CPCT+ algorithm. Measured on 3,600 single-token mutants of real files (6 seeds, 0 crashes):
99.8 % detected on the two holdout seeds (100 % on the four development
seeds) and the first error within one line of the edit in 94–97 % of files
(`tools/quality/recovery.php`, ADR-002, Consequences).

## PHP 8.4 property hooks

ADR-003, SPEC-002. `PropertyNode`/`PropertyHookNode` with `&get`, typed
`set`, short and block bodies, abstract hooks, asymmetric visibility and
hooked promotion. Virtual vs backed follows the RFC. Rules 9810–9813 are
checked against the PHP 8.4 compiler in `PropertyHookRulesTest`.

## Performance

Parse only, against the pinned pure-PHP competitors: nikic/php-parser
5.10.0, microsoft/tolerant-php-parser 0.1.2 and Phpactor's fork.
The [post-PR #195 snapshot](docs/benchmarks/post-195/COMPETITION.md)
at `2cc6bcd` records the [official Performance run 48201074377](https://github.com/KaririCode-PHP/parser/actions/runs/48201074377).
The table gives KaririCode's fastest measured time over the fastest
other engine's, for each frozen corpus (lower is better).

| Runtime | Own | nikic | Symfony |
|---|---:|---:|---:|
| PHP 8.4.28 plain | 0.875 | 0.958 | 0.850 |
| PHP 8.4.28 opcache | 0.766 | 0.757 | 0.747 |
| PHP 8.4.28 jit | 1.093 | 1.064 | 1.051 |
| PHP 8.5.13 plain | 0.934 | 0.977 | 0.888 |
| PHP 8.5.13 opcache | 0.889 | 0.932 | 0.840 |
| PHP 8.5.13 jit | 1.029 | 1.035 | 0.999 |
| PHP 8.6.0 plain | 0.789 | 0.826 | 0.760 |
| PHP 8.6.0 opcache | 0.881 | 0.925 | 0.831 |
| PHP 8.6.0 jit | 0.990 | 0.964 | 0.924 |

KaririCode recorded the lowest observed time in 18/18 non-JIT lanes
and 4/9 tracing JIT lanes, including 3/3 tracing lanes on PHP 8.6.
These are fastest-sample observations on hosted runners, not a
statistical claim of universal leadership; some margins are near ties,
and tolerant-parser acceptance differs on some corpora in the earlier
audit. See the [full statistical audit of the previous production revision](docs/benchmarks/competitive-audit/README.md)
for acceptance, P50/P95/P99, memory and AST lifecycle trade-offs.
Those results have not been regenerated for the new revision.

The instruction gate (ADR-021) passed on all three corpora, with
KaririCode/nikic ratios of 0.683633, 0.681764 and 0.687943 (nikic,
Symfony, own respectively). These are instruction counts, not elapsed
time. The pre-push hook (`git config core.hooksPath .githooks`)
and CI retain the existing 1% tolerance against
`tools/quality/performance-baseline.json`. The competition runs on
tags, weekly and on request; ADR-022 and SPEC-004 record JIT trade-offs.

The parser builds a span's line and column when they are first read:
reading every position of a tree costs about 0.4 µs per position, so a
consumer that reads them all gains little over the previous release.
With `optimize: true`, re-parsing an unchanged source costs one cache
lookup (ADR-009, ADR-012). The streaming-memory benchmark reports PHP
heap and Linux peak RSS for history, window and full-parse runs; see
SPEC-004.

## Experimental analysis engine

`KaririCode\Parser\Semantic` also holds an analysis engine for static
analysers — control flow, data flow, abstract types, aliases, an abstract
heap, array shapes, effects, a call graph and nominal resolution — tagged
`@experimental` (ADR-019). It runs when a caller invokes it;
[docs/experimental-analysis.md](docs/experimental-analysis.md) documents
each part, its preconditions and its limits.

## Architecture

```
Source ─► Optimize? ─► Lex ─► Parse ─► Bind ─► TypeCheck ─► ParseResult
          (AST memo,    │       │        │         └─ hook rules 9810–9814
           ADR-009)     │       │        └─ SymbolTable, BuiltinRegistry (ADR-004)
                        │       └─ recursive descent + Pratt TDOP + string interpolation
                        └─ PhpLexer::tokens() generator, read through TokenCursor
```

Completed passes are timed in `ParseResult::$passTimings`. Lex measures outer generator execution; Parse excludes that duration, with nested interpolation remaining Parse work. Cache hits skip Lex/Parse. Resource-aborted parses return no complete timing record.

`KaririCodeEventDispatcherBridge::emitResult()` reports each recorded timing as an
`Event\PassCompleted`.

### Verification

**Gates on every change:** PHPStan level max and Psalm level 1 on `src`
and `tests`, php-cs-fixer, the complexity budgets of Spec V4.3.3 §13 and
the PHPUnit suites, with nikic/php-parser and the Zend compilers as
oracles. Mutation testing mutates the changed lines of each pull request
and push under the thresholds of the full gate (MSI and covered MSI of
90 %); the ten-shard full gate runs on release tags, weekly and on request
(ADR-017). The instruction gate of ADR-021 runs at push and on main.

**Conformance corpus:** php-src's `.phpt` sources at 8.4.28, 8.5.13 and
8.6.0 and the 100 most popular Packagist packages, compiled by Zend for
each target (`php -n -l`) and parsed by the parser and nikic/php-parser.
At `b9ca750`, on each target, the parser rejects no package source Zend
compiles (15,808 sources) and one php-src source Zend compiles (a nesting
deeper than the parser's limit of 1,024 levels), rejects every php-src
source Zend rejects with a parse error, and agrees with Zend on 97.59 % to
97.64 % of the php-src cases; the other disagreements are compile-time
checks the parser does not make. See
[docs/quality/conformance.md](docs/quality/conformance.md); each release
carries the report.

**Evidence:** the [P0 acceptance ledger](docs/quality/p0-acceptance-ledger.md)
and [QD-V433](docs/quality/QD-V433-COMPLIANCE.md) record the evidence of
each revision; QD-V433 also keeps the measurements of 2026-11-28, which
predate the resource hardening, as history.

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
- The semantic passes check what this README lists (property hooks, constant expressions, NoDiscard, write contexts, deprecations, class linking and magic method signatures); other compile-time checks Zend makes are not made (conformance report), and the binder is not a project-wide index.

- Error recovery is a lexical heuristic borrowing CPCT+'s acceptance criterion, not CPCT+. Its single-token probes add only 0.4–1.5 pp of declaration retention over panic mode, and on four of six seeds it reports slightly more error lines per file than nikic (ADR-002, Consequences).
- Invalid-code detection is high, not proven complete: the recovery benchmark still finds mutants accepted without an error.
- The runtime-reflection fallback of `BuiltinRegistry` knows only the extensions loaded in the analysing PHP; the curated list is the portable baseline (ADR-004). With a target, `new BuiltinRegistry($target)`, the built-ins php-src added or removed after PHP 8.4 follow the target instead (ADR-004 §4.5).
- Recovery mutants are synthetic single-token edits of library code, not recorded editing sessions.
- Input nested deeper than 1024 levels, or chaining more than 8192 operators on one path of an expression, is rejected with one error, 9625 (ADR-012).

## Ecosystem

| Integration | Bridge | Contract |
|---|---|---|
| kariricode/cache, any PSR-16 cache | `KaririCodeCacheBridge` | duck-typed `get`/`set`; versioned keys `parser.<sha224>`; a tree nested deeper than 512 levels stays in process |
| Token-stream consumers | `KaririCodeDataFlowBridge` (experimental) | generator token stream, one token held at a time |
| Any PSR-14 dispatcher | `KaririCodeEventDispatcherBridge` | duck-typed `dispatch`; `Event\PassCompleted` per pass |
| LSP clients | `LspDiagnosticBridge` | LSP 3.17 diagnostics, UTF-8/16/32 positions |
| Metrics exporters | — | per-pass timings in `ParseResult` |

The bridges depend on none of these packages: the cache and the
dispatcher are any objects with the methods the bridge calls.

## Errors

Block 9500–9999 of the ecosystem registry, prefix PS (SPEC-001, ADR-011):

| Sub-range | Pass |
|---|---|
| 9500–9599 | Lexer |
| 9600–9699 | Parser / syntax |
| 9700–9799 | Binder (9700 reserved) |
| 9800–9899 | TypeChecker |
| 9900–9989 | Grammar / plugins |
| 9990–9999 | Pipeline exceptions |

Syntax and semantic errors are diagnostics with these codes. The package returns resource exhaustion as diagnostic 9626 with a null AST. Configuration and strict-printing failures use `ConfigurationException`, which
implements the marker `ParserException`, carries a `PsCode` case — 9900 for
a grammar registered twice, 9990 for an expression parser without its
statement context, 9991 for an unprintable node — and starts its message with `[PS_<code>]`. Invalid window marks and reentrant parser use raise `LogicException` as API misuse.

## Conformance

| Standard | Declared in `composer.json` |
|---|---|
| KaririCode Specification | V4.3.3 |
| ARFA | 1.3, level 1 |
| OWASP ASVS | 5.0, level 2 |
| Error codes | PS 9500–9999 |

The quality gates and their latest results:
[QD-V433-COMPLIANCE](docs/quality/QD-V433-COMPLIANCE.md).

## Development

The tools come from
[KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`); nothing
is in `require-dev`.

```bash
composer install   # the runtime dependencies
kcode init         # the toolchain pinned in devkit.php, into .kcode/
composer check     # every gate: style, static analysis, complexity, tests, mutation
composer test      # the test suites
composer mutation  # mutation testing
composer security  # Composer audit and the secret scan
composer sbom      # CycloneDX SBOM
```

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
| [ADR-013](docs/ADR/ADR-013-streaming-and-resource-budgets.md) | Streaming cursor, resource limits and semantic cancellation |
| [ADR-014](docs/ADR/ADR-014-indexed-native-path.md) | Indexed native path |
| [ADR-015](docs/ADR/ADR-015-comments-in-the-ast.md) | Comments and doc comments in the tree |
| [ADR-016](docs/ADR/ADR-016-write-contexts-and-deprecations.md) | Write contexts and compile-time deprecations, by target version |
| [ADR-017](docs/ADR/ADR-017-selective-mutation-in-routine-ci.md) | Selective mutation in routine CI |
| [ADR-018](docs/ADR/ADR-018-compile-time-class-linking.md) | Compile-time class linking |
| [ADR-019](docs/ADR/ADR-019-public-api-and-compatibility.md) | Public API surface, compatibility and deprecation |
| [ADR-020](docs/ADR/ADR-020-lazy-span-positions.md) | Lazy span positions |
| [ADR-021](docs/ADR/ADR-021-performance-locks.md) | Performance locks |
| [ADR-022](docs/ADR/ADR-022-jit-friendly-syntax-pass.md) | JIT-friendly syntax pass |
| [UPGRADING](UPGRADING.md) | What to change from one release to the next |
| [Experimental analysis](docs/experimental-analysis.md) | The analysis engine of `KaririCode\Parser\Semantic` |
| [Conformance](docs/quality/conformance.md) | php-src's tests and popular packages compiled by Zend, per target |
| [Conformance report](docs/quality/conformance-report.md) | Every disagreement with Zend, by message |
| [PHP 8.6 readiness](docs/quality/php86-readiness.md) and [review](docs/quality/php86-review.md) | Each PHP 8.6 change and the differential review of the target |
| [Mago differential](docs/quality/mago.md) | Mago's verdicts on the conformance corpus, run by the maintainer |
| [SPEC-001](docs/SPEC/SPEC-001-error-code-ranges.md) | Error codes |
| [SPEC-002](docs/SPEC/SPEC-002-php84-property-hooks-grammar.md) | Property hooks grammar |
| [SPEC-003](docs/SPEC/SPEC-003-arfa13-compliance-matrix.md) | ARFA 1.3 matrix and quality gates |
| [SPEC-004](docs/SPEC/SPEC-004-performance-optimisation-catalogue.md) | Performance catalogue |
| [QD-V433](docs/quality/QD-V433-COMPLIANCE.md) | Spec V4.3.3 quality record |
| [SECURITY](SECURITY.md) | Threat model, ASVS 5.0, supply chain |
| [CONTRIBUTING](CONTRIBUTING.md) | Development with kcode and the gates |

## Security

Report a vulnerability privately, as [SECURITY.md](SECURITY.md) describes;
please do not open a public issue.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the setup and the code rules.
Questions and bug reports go to
[GitHub issues](https://github.com/KaririCode-PHP/parser/issues); pull requests
must pass `composer check`.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

[MIT](LICENSE) © Walmir Silva
