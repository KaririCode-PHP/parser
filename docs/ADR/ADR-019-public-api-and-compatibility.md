# ADR-019: Public API Surface, Compatibility and Deprecation

## Status

Accepted — PR #169.

## Date

2026-12-04

## Context

`kariricode/parser` is released with SemVer tags (`vX.Y.Z`, CHANGELOG),
but it never said what SemVer covers. At revision `2504106` six of its 279
source files carried `@internal`; nothing marked the rest as public. A
consumer could not tell `PhpParser`, which the README builds, from
`ExpressionParser`, which only `PhpParser` should build, or from
`ControlFlowBuilder`, which the README documents under "experimental".
Three facts make the question sharper:

- The package uses named arguments everywhere (ARFA §30), and PHP 8 makes
  parameter names part of a call: renaming a parameter of a public method
  breaks callers as surely as removing it.
- About a hundred classes of `KaririCode\Parser\Core\Semantic` are the analysis
  engine the README documents section by section as experimental: useful,
  public, and still changing with each release.
- The parser follows Zend: what it reports may change because Zend's
  wording changes or because the parser makes a compile-time check it did
  not make before (ADR-016, ADR-018). That is the point of the package,
  not a break.

### Prior Art

- nikic/php-parser states its compatibility in `UPGRADE-*.md` files per
  major and marks internals `@internal`; its node classes and their
  properties are public API.
- Symfony's backward compatibility promise: classes and methods tagged
  `@internal` or `@experimental` are excluded; deprecations land in a
  minor with `@deprecated` and are removed in the next major.
- Static analysers read the tags: Psalm reports uses of `@internal` and
  `@deprecated` elements out of the box, PHPStan reports `@deprecated`
  ones with phpstan/phpstan-deprecation-rules, so the tags reach
  consumers through the tools they already run.

## Decision

1. Every class, interface, trait and enum of `src` carries exactly one
   tier in its docblock:
   - `@api` (146 types): stable, under the compatibility promise. The
     entry points and everything they expose: `PhpParser`, `PhpLexer`,
     `TokenCursor`, `ResourceBudget`, `AstCache`, the value objects, the
     diagnostics, the AST nodes, the visitors and the printer, the
     contracts, the exceptions, the integration bridges, the grammar
     registry, `NameBinder`, `PhpTypeChecker`, `SymbolTable`,
     `BuiltinRegistry` and the enums they use.
   - `@experimental` (113 types): public, outside the promise: the
     analysis engine of `KaririCode\Parser\Core\Semantic` (control flow, data
     flow, types, heap, references, call graphs, NoDiscard inference),
     `DataFlowDomain`, `KaririCodeDataFlowBridge`, `IncrementalParser` and
     the enums only they use. They may change in a minor release, with a
     CHANGELOG entry.
   - `@internal` (52 types): implementation, no promise: the lexer's and
     the Pratt engine's helpers, error recovery, the type checker's rule
     classes, compile-time linking (ADR-018). A public method of a stable
     type that only the package calls is tagged `@internal` too
     (`PhpLexer::fragment()`, the `StatementContext` methods of
     `PhpParser`).
2. Within a major version, for `@api` types, a release does not remove or
   rename a type, a public method, a public property, a constant or an
   enum case; does not rename, reorder, retype or make required a
   parameter, nor narrow what it accepts; does not widen a return type or
   change the exceptions a method documents; does not add a method to an
   interface (a new interface does that); keeps every diagnostic code with
   its meaning (SPEC-001) and every `NodeKind`. Value objects keep their
   public properties.
3. The promise does not cover, in any tier:
   - the text of diagnostic messages: they are Zend's and follow Zend;
   - diagnostics for code Zend rejects: a minor may report more of it,
     never code Zend compiles (the conformance corpus guards this);
   - the default target version: it is the newest PHP release the parser
     supports, and a minor may raise it when it supports a new one, as
     UPGRADING.md then says, with `targetVersion` to keep the previous;
   - spans, recovery and the order of diagnostics, which follow Zend and
     nikic/php-parser more closely release by release;
   - cache formats, which are versioned (`ast-v6`) and invalidated, not
     migrated; performance and memory.
4. Deprecation: an `@api` element is deprecated in a minor release with
   `@deprecated <version> <replacement>` in its docblock, a Deprecated
   entry in the CHANGELOG and a note in UPGRADING.md. It keeps working
   until the next major release, which removes it, and at least one minor
   release separates the two. Deprecations raise no runtime notice:
   static analysis reports `@deprecated` where it is used.
5. `UPGRADING.md` lists, per release, what a consumer must change or may
   notice, newest first.
6. `tests/Conformance/ApiSurfaceTest.php` checks that every type has one
   tier, that the stable surface (public methods not tagged `@internal`,
   public properties, parents) exposes only `@api` types, with each
   exception listed and explained (one: the optional comment buffer of
   `PhpLexer::tokens()`), and that the entry points are stable.

## Consequences

### Positive

- Consumers and their static analysers can tell stable, experimental and
  internal code apart, and the experimental engine can keep evolving.
- The test keeps a stable signature from exposing an internal type: it
  found nine such exposures, resolved by making `TokenCursor` (the return
  type of `Lexer::stream()`) stable and tagging the parser's plumbing
  methods `@internal`.

### Negative

- The stable surface is large: 84 AST node classes, whose constructors
  take every child, are part of it. Adding a child to a node is a major
  change unless it comes as an optional last parameter.
- `@experimental` is a convention, not a PHPDoc standard: PHPStan and
  Psalm do not report its use; the README and this ADR are where a
  consumer learns it.

## Alternatives Considered

| Alternative | Reason not selected |
|---|---|
| `@internal` only, the rest implied public | The experimental engine would fall under the promise, or be marked internal while the README documents it |
| An `Internal` namespace | Renames half of `src`, itself a break, for what a tag says |
| Attributes (`#[Api]`) instead of tags | No tool reads them; the tags reach PHPStan, Psalm and IDEs |
| Runtime notices for deprecations (`E_USER_DEPRECATED`) | Noise in production for what static analysis already reports |

## References

- ADR-016, ADR-018; SPEC-001 (diagnostic codes).
- [Semantic Versioning 2.0.0](https://semver.org/).
- Symfony, [Our Backward Compatibility Promise](https://symfony.com/doc/current/contributing/code/bc.html).
- nikic/php-parser, `UPGRADE-5.0.md`.
