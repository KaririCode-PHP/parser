# Upgrading

What a consumer of `kariricode/parser` has to change, or may notice, from
one release to the next, newest first. What the compatibility promise
covers is in [ADR-019](docs/ADR/ADR-019-public-api-and-compatibility.md);
every change is in the [CHANGELOG](CHANGELOG.md).

## From 4.13 to the next release

### The default target is PHP 8.6

`ParseConfig` and `SemanticContext` target `PhpVersion::Php86` (was
`Php85`): PHP 8.6 syntax is accepted, and PHP 8.6's compile errors and
deprecations are reported. To keep checking code for PHP 8.5:

```php
$config = new ParseConfig(targetVersion: PhpVersion::Php85);
```

### More code Zend rejects is reported

With `PhpTypeChecker` (as the README builds the parser), the parser links
classes as Zend links them while it compiles a file and checks magic
method signatures (ADR-018). Sources that Zend rejects, and the parser
accepted, now get error 9819 with Zend's message, for example
`Declaration of B::f(string $x) must be compatible with A::f(int $x)`.
An override of a method of PHP whose return type is tentative gets
deprecation 9630 unless `#[\ReturnTypeWillChange]` marks it. Code Zend
compiles is not affected: the conformance corpus checks it for every
target.

Other compile-time checks were added the same way: write contexts and
compile-time deprecations (ADR-016), and the PHP 8.5 deprecation of
`$http_response_header`. Deprecations are warnings: `hasErrors()` does not
change with them.

### Spans

A node built on a parenthesized expression spans its parentheses, as in
nikic/php-parser: `(new A)->m()` starts at `(`. Code that slices the
source by span, or compares spans with stored values, sees the wider
range.

A span the parser builds holds two byte offsets and builds `start` and
`end` the first time they are read (ADR-020). Reading them works as
before; three things change:

- Compare spans with `$a->equals($b)`. `==` compares a span's properties,
  so a parsed span is not `==` to `new Span($start, $end)` built from the
  same positions, and PHPUnit's `assertEquals()` tells them apart too.
- `startOffset` and `endOffset` give the offsets without building a
  position: prefer them to `start->offset` and `end->offset`.
- Two spans that start at the same byte no longer share one `Position`
  object: compare positions by value, not with `===`.

`Span` is `final` but no longer `readonly`; its properties are still
written only by the class itself. Serialized spans and trees are
unchanged.

### Comments

Statements, class members, parameters, enum cases, hooks and `switch`
cases keep the comments before them: `Node::comments()` and
`Node::docComment()` (ADR-015). Nothing to change; a custom printer that
did not expect them can ignore them.

### Cache

`KaririCodeCacheBridge` stores trees under the `ast-v6` namespace: trees
cached by an earlier release are not served and are parsed again.

### API tiers

Every type now says whether it is `@api`, `@experimental` or `@internal`
(ADR-019). `TokenCursor`, the return type of `Lexer::stream()`, is part of
the stable API. If you call a type or method tagged `@internal`, move to
the stable API: it may change in any release.

## From 4.0 to 4.1

- `LspDiagnosticBridge::toLsp()` takes the source text and a
  `PositionEncoding` (UTF-16 by default, LSP 3.17); it emitted byte offsets
  as LSP characters.
- The items of `StaticVarNode` are `StaticVariableNode`s (were
  `AssignNode` or `VariableNode`).
- Strings that interpolate are `InterpolatedStringNode`s, with decoded
  literal parts; backtick literals always are.
