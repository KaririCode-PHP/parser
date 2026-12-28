# KaririCode Parser

[![CI](https://github.com/KaririCode-PHP/parser/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/parser/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/parser)](https://packagist.org/packages/kariricode/parser)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#development-and-quality)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%202-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.8.1-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.8.1)

Error-tolerant PHP parser, written in PHP, for IDEs, linters and source
analysis. Supports PHP 8.4, 8.5 and 8.6 targets, immutable AST nodes,
round-trip printing and LSP diagnostics.

## Features

- Recursive descent and Pratt TDOP expression parsing, including string
  interpolation, attributes, property hooks and version-specific syntax.
- Error recovery with partial ASTs and structured diagnostics.
- Source spans, comments and doc comments, visitors and pretty printing.
- Optional name binding, targeted compile-time checks and AST memoisation.
- Streaming lexer/cursor, optional resource budgets and cooperative cancellation.
- LSP position encodings and cache/event integration.

Requires PHP 8.4 or later. The default language target is PHP 8.6;
select Php84 or Php85 explicitly when needed. Runtime dependencies are
kariricode/contract and kariricode/exception. The optional ext-tokenizer
enables the indexed native lexer on eligible sources; the custom lexer
remains available.

## Installation

```bash
composer require kariricode/parser
```

## Usage

```php
use KaririCode\Parser\Core\Diagnostic\DefaultDiagnosticFormatter;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\ValueObject\ParseConfig;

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

## Target versions and resource limits

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;

$config = new ParseConfig(
    targetVersion: PhpVersion::Php84,
    limits: new ResourceLimits(
        maxSourceBytes: 1048576,
        maxTokens: 100000,
        maxDurationMs: 500,
    ),
);

$result = (new PhpParser())->parse('<?php $slug = $title |> trim(...);', $config);

assert($result->diagnostics->errors()[0]->code === 9631);   // the pipe operator is PHP 8.5 syntax
```

Limits are opt-in and bypass memoisation. Resource exhaustion returns a
null AST and diagnostic 9626. Time and cancellation checks are
cooperative, not hard CPU or memory limits; isolate untrusted parsing
in a host-controlled process when hard limits are required. Use one
parser per concurrent request. See the [usage guide](docs/usage.md).

## Performance

The latest independently verified competition snapshot is the
[post-PR #197 run](docs/benchmarks/jit-engineering-closure/OFFICIAL-CI.md)
on production revision 4775254. Across three frozen corpora and PHP
8.4/8.5/8.6, KaririCode recorded the lowest observed parse time in
18/18 non-JIT scenarios and 5/9 tracing JIT scenarios, against the
pinned nikic, Microsoft and Phpactor parsers. The non-JIT Cachegrind
instruction gate measured 32.24–32.69% fewer instructions than nikic.

The subsequent [PR #274 candidate run](https://github.com/KaririCode-PHP/parser/actions/runs/52206289612)
(`6555063`, PHP 8.4–8.6) retained all 18 non-JIT wins in the four-parser
competition. The ADR-021 instruction ratios against nikic were 0.6745,
0.6748 and 0.6733 (nikic, Symfony and KaririCode corpora), respectively:
32.5–32.7% fewer instructions, within the unchanged locked budget.
Tracing JIT led in one of nine scenarios; the other eight favoured
nikic. The paired historical comparison stopped at dependency
preparation, so this run does not establish paired latency or release
certification.

These are workload-specific observations, not a claim of universal
leadership: the competition uses fastest samples, some margins are
near ties and tolerant-parser acceptance can differ. PHP 8.4 tracing
JIT still trails nikic. See the [statistical audit](docs/benchmarks/competitive-audit/README.md)
for its separately identified historical revision, latency distributions,
memory and lifecycle results, and [SPEC-004](docs/SPEC/SPEC-004-performance-optimisation-catalogue.md)
for the engineering catalogue.

## Architecture

```text
Source → Lex → Parse → optional Bind → optional TypeCheck → ParseResult
           ↑      ↑
       TokenCursor   Pratt TDOP / recursive descent
```

With optimize enabled, an eligible unchanged source can reuse a cached
AST. Pass timings are exposed in ParseResult. See the
[architecture decisions](docs/ADR/) for implementation details.

## Compatibility and limits

Public API follows SemVer; experimental analysis interfaces may change
in a minor release, and internal interfaces may change at any time
([ADR-019](docs/ADR/ADR-019-public-api-and-compatibility.md)).
The parser performs selected compiler checks, not all Zend checks or
project-wide semantic analysis. Recovery is heuristic; incremental
change boundaries do not imply subtree reuse. Strict printing rejects
unsupported/error nodes; tolerant printing remains the default.
See [conformance](docs/quality/conformance.md) and
[UPGRADING](UPGRADING.md).

## Integrations

- PSR-16-compatible caching via KaririCodeCacheBridge.
- PSR-14-compatible events via KaririCodeEventDispatcherBridge.
- LSP 3.17 diagnostics via LspDiagnosticBridge, with UTF-8/16/32 positions.
- Experimental token streaming and semantic-analysis facilities.

See the [usage guide](docs/usage.md#ecosystem) and
[experimental analysis](docs/experimental-analysis.md).

## Development and quality

```bash
composer install
kcode init
composer check
composer test
kcode test --group=fail-closed
composer security
```

The toolchain is provided by [KaririCode Devkit](https://github.com/KaririCode-PHP/devkit).
CI checks coding standards, PHPStan, Psalm, complexity, PHPUnit,
changed-line mutation testing and differential conformance. The
performance workflow enforces ADR-021 instruction locks. Full-library
mutation certification and conformance are separate release evidence.
The package declares KaririCode Specification 4.8.1, ARFA 1.3 level 1,
ASVS 5.0 level 2 and error-code range PS 9500–9999, checked with KaririCode
Devkit 1.9.0; see the historical [compliance record](docs/quality/QD-V480-COMPLIANCE.md).
Development uses the admitted DevKit 1.14.0 and its E-099 cognitive checks;
the historical admission record is unchanged. The candidate G6 assessment
uses the independently verified DevKit 1.14.2.

## Documentation

- [Tutorial: build a checker](docs/tutorials/first-checker.md): parse,
  read the errors and walk the tree, step by step
- [How-to guides](docs/README.md#guides): editor diagnostics, untrusted
  code, rewriting, PHP versions, caching
- [How the parser works](docs/explanation/how-the-parser-works.md) and
  [why a broken file still has a tree](docs/explanation/error-recovery.md)
- [Usage and integration guide](docs/usage.md)
- [Documentation index](docs/README.md)
- [Language compatibility and conformance](docs/quality/conformance.md)
- [PHP 8.6 readiness](docs/quality/php86-readiness.md)
- [Performance and reproducibility](docs/benchmarks/jit-engineering-closure/OFFICIAL-CI.md)
- [Changelog](CHANGELOG.md) and [upgrade guide](UPGRADING.md)

## Security

Report vulnerabilities privately according to [SECURITY.md](SECURITY.md).
Do not open a public issue for a security report.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Questions and ordinary bug
reports belong in [GitHub issues](https://github.com/KaririCode-PHP/parser/issues).

## License

[MIT](https://github.com/KaririCode-PHP/devkit/blob/main/LICENSE) © Walmir Silva / KaririCode Framework
