# What a version number promises

The parser follows Semantic Versioning, and every type of `src` says in its
docblock which part of the promise it is under: `@api`, `@experimental` or
`@internal`. This page explains what each tier means for code that depends on
the parser, what the promise covers, what it does not and why, and how a
change reaches you. The decision and its alternatives are in
[ADR-019](../ADR/ADR-019-public-api-and-compatibility.md).

## Three tiers

| Tier | What it is | What a release may do |
| --- | --- | --- |
| `@api` | The parser, the lexer, the value objects, the diagnostics, the tree's nodes, the visitors, the printer, the contracts, the exceptions, the bridges, the binder and the type checker | Nothing that breaks a caller before the next major release |
| `@experimental` | The analysis engine of `KaririCode\Parser\Core\Semantic` (control flow, data flow, types, heap, call graphs), the data-flow bridge and `IncrementalParser` | Change in a minor release, with a CHANGELOG entry |
| `@internal` | The helpers of the lexer and of the expression engine, error recovery, the type checker's rules | Change at any time |

A public method that only the package itself calls is tagged `@internal` even
in an `@api` class, as `PhpLexer::fragment()` is. The test suite checks that
every type has one tier and that no `@api` signature exposes a type of another
tier, save one exception it lists and explains
(`tests/Conformance/ApiSurfaceTest.php`). Psalm reports the use of an
`@internal` element out of the box; `@experimental` is a convention of this
package that no analyser reads, which is why this page and the README say it.

## What the promise covers

Within a major version, for `@api` types, a release does not:

- remove or rename a type, a public method, a public property, a constant or
  an enum case;
- rename, reorder or retype a parameter, make it required, or narrow what it
  accepts. Parameter names count, because PHP 8 callers can pass arguments by
  name;
- widen a return type, or change the exceptions a method documents;
- add a method to an interface (a new interface does that);
- change the meaning of a diagnostic code or remove a `NodeKind`.

## What it does not cover, and why

- **The text of the diagnostics.** The messages are those of PHP's compiler,
  and they change when PHP's do. Match on `$diagnostic->code`, which is
  stable, never on the message.
- **New diagnostics for code PHP rejects.** A minor release may report more of
  what PHP's compiler refuses, because the parser makes a check it did not make
  before; that is the point of the package. It never starts rejecting code PHP
  compiles: the conformance corpus guards that.
- **The default target version.** It is the newest PHP the parser supports,
  and a minor release that supports a new PHP raises it. Pass `targetVersion`
  to keep checking against the version you run.
- **Spans, recovery and the order of diagnostics.** They follow PHP and
  nikic/php-parser more closely release after release.
- **Cache formats, speed and memory.** Cached trees are versioned and
  invalidated, not migrated. A slower release is not a break either, though
  the performance locks of CI guard against one.

## How a change reaches you

An `@api` element to be removed is first deprecated in a minor release: its
docblock gets `@deprecated <version> <replacement>`, the CHANGELOG a
Deprecated entry and [UPGRADING.md](../../UPGRADING.md) a note on what to use
instead. It keeps working until the next major release removes it, with at
least one minor release in between. There is no runtime notice:
PHPStan, with phpstan/phpstan-deprecation-rules, and Psalm report where a
deprecated element is used, so the warning reaches you in the analysis you
already run, not in production logs.

Before you upgrade, read the release's section of UPGRADING.md: it lists, per
release and newest first, what you must change and what you may notice.

## Related

- [ADR-019](../ADR/ADR-019-public-api-and-compatibility.md): the decision,
  its prior art and the alternatives.
- [SPEC-001](../SPEC/SPEC-001-error-code-ranges.md): the diagnostic codes the
  promise keeps.
- [Check code against a PHP version](../how-to/check-for-a-php-version.md):
  choosing the target instead of relying on the default.
