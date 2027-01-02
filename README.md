# KaririCode Parser

[![CI](https://github.com/KaririCode-PHP/parser/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/parser/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/parser)](https://packagist.org/packages/kariricode/parser)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%202-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.12.0-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.12.0)

Error-tolerant PHP parser in PHP: a typed syntax tree, the errors found and their positions, for tools that read code.

A tool that reads PHP code often meets a file that is not finished: a missing
semicolon, a brace still open, a conflict half resolved. PHP itself stops at the
first syntax error. This library repairs or skips the broken part and goes on,
so the tool gets a tree of the rest of the file and a list of what is wrong and
where. Use it to write a linter or a custom check for a team, show errors in an
editor while a person types, change code across a project, or find what a newer
PHP deprecates before you upgrade.

It reads PHP 8.4, 8.5 and 8.6 code, whichever of them it runs on. It needs no
framework, no running service and no extension outside a default build of PHP.
It never runs the code it reads, and it reads one source text at a time.

## Contents

- [Overview](#overview)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Compile-time checks](#compile-time-checks)
- [Target versions and resource limits](#target-versions-and-resource-limits)
- [Integrations](#integrations)
- [Performance](#performance)
- [Limits](#limits)
- [Architecture](#architecture)
- [Ecosystem](#ecosystem)
- [Errors](#errors)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Upgrading](#upgrading)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

You give the parser a string of PHP and get a `ParseResult`: the tree, the
diagnostics and the time of each pass. A mistake in the source is a diagnostic,
with a stable code and a position, and never an exception. Two more passes are
optional: one records the names a file declares, the other makes checks that
the PHP compiler makes after the syntax. The tree does not change once built, so
you read it with visitors, and a visitor that replaces a node gives you a new
tree.

| You want to | Use | See |
|---|---|---|
| write a check or a linter | `PhpParser`, `NodeTraverser` | [Tutorial](docs/tutorials/first-checker.md) |
| show errors in an editor | `LspDiagnosticBridge` | [Report errors to an editor](docs/how-to/report-errors-to-an-editor.md) |
| change code automatically | `NameResolver`, the positions of the tree or `PrettyPrinter` | [Rewrite code](docs/how-to/rewrite-code.md) |
| check a project against a PHP version | `ParseConfig(targetVersion: …)` | [Check code against a PHP version](docs/how-to/check-for-a-php-version.md) |
| find more of what `php -l` rejects | `NameBinder` with `PhpTypeChecker` | [Compile-time checks](#compile-time-checks) |
| read code sent by a stranger | `ResourceLimits` | [Parse untrusted code](docs/how-to/parse-untrusted-code.md) |
| parse the same files many times | `AstCache`, `KaririCodeCacheBridge` | [Cache trees](docs/how-to/cache-and-observe-parses.md) |

**Boundaries.** The library is a component for tools, not a tool: it has no
command line, and finding the files, choosing the rules and writing the changes
to disk are yours. It has no language server, only the diagnostics in the form
that one sends. It does not infer the types of a project as PHPStan and Psalm
do. To run ready-made analysis and formatting tools, use
[KaririCode Devkit](https://github.com/KaririCode-PHP/devkit).

## Features

**Reading code**

- **PHP syntax.** Typed nodes for the language up to PHP 8.6: property hooks,
  attributes, enums, `match`, string interpolation, the pipe operator of PHP 8.5
  and the partial application of PHP 8.6. HTML around the PHP tags is kept.
  [How the parser works](docs/explanation/how-the-parser-works.md)
- **Error recovery.** A stray token is dropped or a missing one supplied; when
  that does not work, the parser leaves an error node and skips to where it can
  go on. Errors right after the first one are reported as information, because
  they are often its echo.
  [Why a broken file still has a tree](docs/explanation/error-recovery.md)
- **Positions and comments.** Each node knows where its text starts and ends.
  Comments stay with the statement, member or parameter that they describe.
  [Comments](docs/usage.md#comments-and-doc-comments)
- **Tokens.** The lexer also works alone, as a stream that you read forward and
  rewind. [How the parser works](docs/explanation/how-the-parser-works.md)

**Checking code**

| What is checked | Needs | See |
|---|---|---|
| syntax, and syntax newer than the target version | the parser alone | [Target versions](#target-versions-and-resource-limits) |
| invalid write targets, and syntax that the target version deprecates | the parser alone | [PHP 8.6](docs/usage.md#php-86) |
| a function declared twice, imports that conflict, `break` outside a loop, hooks, constant expressions, ignored `#[\NoDiscard]` results | `NameBinder` and `PhpTypeChecker` | [Compile-time checks](#compile-time-checks) |
| incompatible overrides, final and abstract members, for classes whose parents are in the same file or in PHP | `NameBinder` and `PhpTypeChecker` | [Class linking](docs/usage.md#class-linking) |

- **Symbols.** A table of the classes, functions and imports that the file
  declares outside a namespace, and a list of PHP's own names by version. A
  resolver of yours adds the names of a framework.
  [ADR-004](docs/ADR/ADR-004-builtin-registry-strategy.md)

**Working with the tree**

- **Visitors.** Walk the tree, collect nodes, replace or annotate them; the
  original tree stays as it was. [Tutorial](docs/tutorials/first-checker.md)
- **Full names.** A class name is resolved through the namespace and the `use`
  imports. [Rewrite code](docs/how-to/rewrite-code.md)
- **Printing.** The tree becomes PHP again, in a uniform layout, or a text dump
  for debugging. A strict mode refuses a tree with error nodes.
  [Rewrite code](docs/how-to/rewrite-code.md)

**Running it in a tool**

- **Limits and cancellation.** Ceilings on bytes, tokens, nodes, depth and time,
  and a function of yours that can stop the parse.
  [Parse untrusted code](docs/how-to/parse-untrusted-code.md)
- **Reused trees.** A cache in the process, or one shared through any PSR-16
  cache. [Cache trees](docs/how-to/cache-and-observe-parses.md)
- **Diagnostics.** Text for a terminal, or LSP 3.17 with positions in UTF-8,
  UTF-16 or UTF-32. [Integrations](#integrations)
- **Timings.** The duration of each pass, in the result or as events for any
  PSR-14 dispatcher. [Integrations](#integrations)
- **Your own parts.** The binder, the type checker and the formatter are
  contracts that you can implement. `GrammarRegistry` and `#[ParseWith]` only
  record which grammar a tool should use: the parser itself reads PHP and
  nothing else. [Architecture](#architecture)

**Experimental**, and free to change in a minor release: control-flow and
data-flow analysis, abstract types, call graphs, `KaririCodeDataFlowBridge` and
`IncrementalParser`, which estimates the region of an edit and reuses no part of
the tree. [Experimental analysis](docs/experimental-analysis.md)

## Requirements

| Requirement | Version |
|---|---|
| PHP | 8.4 or later |
| ext-ctype | any; enabled in a default build |
| kariricode/contract | ^3.0 |
| kariricode/exception | ^3.0 |
| ext-tokenizer | optional: PHP's own lexer for sources up to 64 KiB parsed without limits; otherwise the lexer of the package |
| a PSR-16 cache, such as kariricode/cache | optional, to share trees between processes |
| a PSR-14 dispatcher | optional, to receive the timings as events |

## Installation

```bash
composer require kariricode/parser
```

## Usage

A semicolon is missing in this function. The parser reports it, repairs it and
returns the whole function:

```php
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

use KaririCode\Parser\Core\Diagnostic\DefaultDiagnosticFormatter;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;

$source = <<<'PHP'
    <?php

    function total(array $items): int
    {
        $sum = array_sum($items)
        return $sum;
    }
    PHP;

$result = (new PhpParser())->parse($source);
$formatter = new DefaultDiagnosticFormatter();

foreach ($result->diagnostics->errors() as $error) {
    echo $formatter->format($error, $source), "\n";
}

assert($result->ast !== null);
echo (new PrettyPrinter())->printFile($result->ast);
```

It prints the error, at line 6 where the next statement begins, and then the
repaired code:

```text
Error[9610] Expected Semicolon, got 'return' at 6:5 (Parse)
<?php

function total(array $items): int {
    $sum = array_sum($items);
    return $sum;
}
```

`$result->diagnostics->all()` also holds the warnings and the repairs, as hints.
The [tutorial](docs/tutorials/first-checker.md) builds a small checker from here.

## Compile-time checks

Some errors are correct syntax that PHP refuses to compile. Give the parser a
binder and a type checker to find those that one file shows:

```php
use KaririCode\Parser\Core\Diagnostic\DefaultDiagnosticFormatter;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;

$source = '<?php class A { public int $x { get; } }';
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$result = $parser->parse($source);

$error = $result->diagnostics->errors()[0];
assert((new DefaultDiagnosticFormatter())->format($error, $source)
    === 'Error[9814] Non-abstract property hook must have a body at 1:33 (TypeCheck)');

// The same diagnostic for an editor: lines and characters counted from 0
$lsp = (new LspDiagnosticBridge())->toLsp($result->diagnostics, $source, PositionEncoding::Utf16);
assert($lsp[0]['range']['start'] === ['line' => 0, 'character' => 32]);
```

The passes do not report an undefined class or function: that needs the other
files of the project. [Conformance](docs/quality/conformance.md) lists the
checks of the PHP compiler that they leave out.

## Target versions and resource limits

This reads code for PHP 8.4, with a ceiling on its size, its tokens and the time:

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

The default target is PHP 8.6. Name the version you run: a minor release that
supports a newer PHP raises the default.

Limits are off until you pass them, and a parse with limits does not use the
cache. A parse that exceeds one returns a null tree and diagnostic 9626. Time
and cancellation are checked between steps, so they are not hard limits on CPU
or memory; for code from strangers, run the parse in a process of its own
([Parse untrusted code](docs/how-to/parse-untrusted-code.md)).

## Integrations

| Integration | Bridge | What you give it |
|---|---|---|
| PSR-16 cache | `KaririCodeCacheBridge` | any object with `get()` and `set()` that stores objects |
| PSR-14 events | `KaririCodeEventDispatcherBridge` | any object with `dispatch()`; `emitResult()` sends one `PassCompleted` for each pass that ran |
| LSP 3.17 editors | `LspDiagnosticBridge` | the diagnostics, the source and the encoding that the editor chose, UTF-16 by default |

The parser calls none of them by itself: your code calls the bridge before or
after the parse. A shared cache must be storage that untrusted people cannot
write to. The file, APCu and Redis storage of `kariricode/cache` rebuilds only
the classes that you allow: give its `PhpSerializer` those of `Core\AST`, `Enum`
and `ValueObject` of this package, or each read is a miss. The [usage guide](docs/usage.md#ecosystem) gives the details.

## Performance

These are measurements of one task, parsing three frozen sets of PHP files, and
not a promise for yours.

- On revision 4775254, against the pinned versions of the nikic, Microsoft and
  Phpactor parsers on PHP 8.4, 8.5 and 8.6, this parser had the lowest time in
  18 of 18 cases without JIT and in 5 of 9 with the tracing JIT. On PHP 8.4 with
  JIT, nikic/php-parser was faster
  ([measurements](docs/benchmarks/jit-engineering-closure/OFFICIAL-CI.md)).
- In the same run it used 32.24 to 32.69% fewer instructions than
  nikic/php-parser, on PHP 8.4 with OPcache and without JIT.
- In a [later run](https://github.com/KaririCode-PHP/parser/actions/runs/52206289612),
  on revision 6555063, the 18 cases without JIT kept that result, and with JIT
  this parser led in 1 of 9; nikic/php-parser led in the other eight. GitHub
  marks that run as failed: the times come from a step that finished, and a
  second comparison, of paired processes, stopped before it measured.

The times are the fastest samples, some differences are close to a tie, and the
parsers do not accept exactly the same files. The
[statistical audit](docs/benchmarks/competitive-audit/README.md) has latency
distributions and memory for an earlier revision, and
[SPEC-004](docs/SPEC/SPEC-004-performance-optimisation-catalogue.md) the
optimisations.

## Limits

- The parser accepts some code that PHP refuses to compile, with or without the
  optional passes, so it does not replace `php -l`. On the tests of php-src it
  accepted, of 27,133 sources, 640 to 652 that PHP rejects, depending on the
  target; with the optional passes, 606 to 623
  ([conformance](docs/quality/conformance.md#results)).
- It sees one source at a time. Undefined names, and classes whose parents are
  in another file, are not checked.
- Nesting deeper than 1,024 levels is an error (9625), although PHP can compile
  it.
- A `declare` whose body is one statement without braces, such as
  `declare(ticks=1) tick();`, is an error (9610), although PHP accepts it. Put
  the body in braces.
- Without limits, a large hostile source can take a long time. Set
  `ResourceLimits`, with `maxDurationMs`, for code from strangers.
- After 50 interpolations without an end in one string (`{$a` with no `}`),
  the braces in the rest of the string are text in the tree, and nothing is
  reported for them. A plain `$a` is still read. `ResourceLimits` replace this
  bound with their own.
- `PrettyPrinter` and `NodeDumper` slow down sharply on very deep trees, and no
  time limit covers them. A lower `maxTreeDepth` in the parse bounds them.
- Recovery is an estimate: code near an error can be missing from the tree, even
  a whole method, and a second, independent error close to the first can appear
  only as information. Check `hasErrors()` before you change code
  ([what recovery cannot do](docs/explanation/error-recovery.md#what-recovery-cannot-do)).
- `PrettyPrinter` does not keep the layout and puts parentheses around every
  binary and ternary expression. To change code and keep its layout, edit the text at the
  positions of the nodes ([Rewrite code](docs/how-to/rewrite-code.md)).
- Comments inside expressions, before `else`, `catch` and `finally`, and before
  a closing brace or the end of the file are not in the tree, so the printer
  loses them ([ADR-015](docs/ADR/ADR-015-comments-in-the-ast.md)).
- `NameResolver` resolves functions and constants like class names. The fallback
  of PHP to the global function is not modelled.
- One parser does one parse at a time: use one for each concurrent request. A
  parse started inside another on the same object throws `LogicException`.

## Architecture

```text
Source → Lex → Parse → optional Bind → optional TypeCheck → ParseResult
           ↑      ↑
       TokenCursor   Pratt TDOP / recursive descent
```

With `optimize: true`, an unchanged source without syntax errors takes its tree
from the cache. The binder and the type checker still run on it. The decisions
behind the design are in the [architecture decision records](docs/ADR/).

You can pass a `Binder`, a `TypeChecker` and an `AstCache` of your own to
`PhpParser`, and a `SymbolResolver` to `NameBinder`.

## Ecosystem

| Package | Role |
|---|---|
| [`kariricode/contract`](https://github.com/KaririCode-PHP/contract) | Required: the shared contracts |
| [`kariricode/exception`](https://github.com/KaririCode-PHP/exception) | Required: the bases of the exceptions |
| [`kariricode/cache`](https://github.com/KaririCode-PHP/cache) | Optional: a PSR-16 cache for shared trees. Its `PhpSerializer` must be told to allow the classes of the tree ([Integrations](#integrations)) |

## Errors

A mistake in the source is a `Diagnostic` in the result, with one of these codes:

| Codes | Reported by |
|---|---|
| 9500–9599 | the lexer |
| 9600–9699 | the parser: syntax, limits, target version, deprecations |
| 9700–9799 | declarations and imports |
| 9800–9899 | the other compile-time checks |

The package throws only when it is configured or called wrongly:

| Code | Class | Thrown when |
|---|---|---|
| PS_9900 | `DuplicateGrammarException` | a grammar is registered twice |
| PS_9990 | `MissingStatementContextException` | an expression parser has no statement parser |
| PS_9991 | `UnprintableNodeException` | the strict printer meets a node that it cannot print |

Each one is a `ConfigurationException` and a `ParserException`, carries a
`PsCode` and starts its message with the code. `LogicException` reports a
parser called in the middle of its own parse, or a mark of the token cursor
restored out of order. Every code is in
[SPEC-001](docs/SPEC/SPEC-001-error-code-ranges.md).

## Conformance

This revision declares KaririCode Specification 4.12.0, ARFA 1.3 level 1 and ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`). Its quality record is [QD-V4120-COMPLIANCE](docs/quality/QD-V4120-COMPLIANCE.md).

The error codes are PS 9500–9999. The parser is also compared with the PHP
compiler: on revision b9ca750 it agreed on 15,807 of 15,808 sources of popular
packages for each target, and on 97.59 to 97.64% of the 27,133 sources taken
from the tests of php-src ([method and results](docs/quality/conformance.md)).

## Compatibility

The package follows Semantic Versioning. Within a major version, the types
marked `@api` keep their names, methods, parameters and constants, and a
diagnostic code keeps its meaning. `@experimental` types may change in a minor
release and `@internal` ones at any time.

The promise leaves out the text of a diagnostic, new diagnostics for code that
PHP rejects, the default target version, exact positions, recovery and the order
of the diagnostics, the format of cached trees, speed and memory. See
[What a version number promises](docs/explanation/stability.md) and
[ADR-019](docs/ADR/ADR-019-public-api-and-compatibility.md).

## Upgrading

[UPGRADING.md](UPGRADING.md) lists, for each release, what to change and what
you may notice.

## Development

The tools come from [KaririCode Devkit](https://github.com/KaririCode-PHP/devkit)
(`kcode`). Install once the release that [ci.yml](.github/workflows/ci.yml) pins
by version and SHA-256, then:

```bash
composer install
kcode init
composer check
composer test
kcode test --group=fail-closed
composer security
```

CI checks the coding standard, PHPStan, Psalm, complexity, PHPUnit, mutation
testing of the changed lines and the comparison with the PHP compiler. A
separate workflow keeps the instruction counts within the limits of
[ADR-021](docs/ADR/ADR-021-performance-locks.md).

## Documentation

- [Tutorial: build a checker](docs/tutorials/first-checker.md): parse,
  read the errors and walk the tree, step by step
- [How-to guides](docs/README.md#guides): editor diagnostics, untrusted
  code, rewriting, PHP versions, caching
- [How the parser works](docs/explanation/how-the-parser-works.md) and
  [why a broken file still has a tree](docs/explanation/error-recovery.md)
- [Usage and integration guide](docs/usage.md)
- [Language compatibility and conformance](docs/quality/conformance.md)
- [PHP 8.6 readiness](docs/quality/php86-readiness.md)
- [Performance and reproducibility](docs/benchmarks/jit-engineering-closure/OFFICIAL-CI.md)
- [Documentation index](docs/README.md)

## Security

Report vulnerabilities privately according to [SECURITY.md](SECURITY.md).
Do not open a public issue for a security report.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Questions and ordinary bug
reports belong in [GitHub issues](https://github.com/KaririCode-PHP/parser/issues).

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

[MIT](https://github.com/KaririCode-PHP/devkit/blob/main/LICENSE) © Walmir Silva / KaririCode Framework
