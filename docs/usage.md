# Usage and integration guide

For installation and a complete quick start, see the [README](../README.md).
The architectural decisions are indexed in [README.md](README.md); this guide
keeps consumer-facing examples and scope notes out of the project landing page.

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
([docs/quality/conformance.md](quality/conformance.md)) compiles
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
Psalm ([docs/quality/php86-review.md](quality/php86-review.md)).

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

`quality/php86-readiness.md` lists the PHP 8.6 changes, what the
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

## Additional reading

- [Resource budgets](ADR/ADR-013-streaming-and-resource-budgets.md)
- [Public API and compatibility](ADR/ADR-019-public-api-and-compatibility.md)
- [Error-code ranges](SPEC/SPEC-001-error-code-ranges.md)
- [Conformance and known divergences](quality/conformance.md)
