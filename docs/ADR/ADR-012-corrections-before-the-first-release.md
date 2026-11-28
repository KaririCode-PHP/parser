# ADR-012: Corrections Before the First Release

## Status

Accepted — V4.1.0

## Date

2026-11-28

## Context

4.1.0 was never released. Its review measured the parser against
nikic/php-parser on a library corpus (ADR-002, SPEC-003); the move to the
KaririCode Specification V4.3.3 gates (ADR-010, ADR-011) and a fixture with
one of every PHP 8.4 construct (`tests/Fixtures/constructs.php`) found
defects of three kinds:

- state and API that the Spec forbids or that had no effect: lookup tables
  built lazily into static properties, three `ParseConfig` fields nothing
  read, a ring buffer nothing used, trivia token kinds the lexer never
  emits;
- behaviour that contradicted its own documentation: a traverser that
  discarded replacements below the root, a cache that served one source's
  tree for another with the same 64-bit hash, an external cache key that
  PSR-16 rejects, an event no PSR-14 listener could subscribe to, a token
  stream that kept every token, positions printed twice;
- constructs the corpus never exercised: `<>`, `<?=`, `<?PHP`, trait
  conflict rules, by-reference arrow functions; and, once the toolchain's
  6,514 files became the corpus, floats such as `.5`, the newline a close
  tag takes, and typed use lists.

Since nothing was released, every correction lands in 4.1.0 itself.

## Decision

| Area | Before | Now |
|---|---|---|
| Lookup tables of `PhpGrammar`, `KeywordMap`, `BindingPower`, `SynchronizationSet`, `IncrementalParser` | built on first use into static properties behind a `$built` flag | typed class constants keyed by `TokenKind` names; no type keeps mutable static state (§5) |
| `BuiltinRegistry` | static, filled by `register()`, two static runtime memos | an instance, owned by `NameBinder`; the curated tiers are constants; the running PHP's internal constants are read once per instance |
| `ParseConfig` | `phpVersion`, `incremental`, `symbolResolver`, read by nothing | removed; the resolver reaches the binder through `NameBinder`'s constructor |
| `TokenBuffer`, `TokenCursor::skipTrivia()`, `TokenKind::Whitespace`, `Comment`, `DocComment` | unused: recovery rewinds `TokenCursor`, the lexer drops trivia | removed |
| `AstCache` | keyed by the xxh3 hash of the source, which it did not keep | keyed by the source text: a hit is exact |
| `KaririCodeCacheBridge` | external key `parser:<xxh3>` | `parser.<sha224>`: PSR-16 reserves `:`, and a crafted collision cannot poison a shared cache |
| `KaririCodeEventDispatcherBridge` | an anonymous event class, the pass as a string | `Event\PassCompleted` with a `PassKind`; `emitResult()` reports every timed pass |
| `KaririCodeDataFlowBridge` | read through `TokenCursor`, which keeps every token | yields from the new `PhpLexer::tokens()` generator |
| `NodeTraverser` | replacements below the root were discarded | each ancestor of a replacement is rebuilt around it; the input tree is unchanged |
| `NameResolver` | `use function` and `use const` mapped onto class names | class imports only |
| Diagnostic messages | ended with their own position; `DefaultDiagnosticFormatter` added the span's again | say what failed; the formatter prints the span's position once, the column counted from 1 |
| `ErrorRecovery::recover()`, `parseBody()`, `parseStatementsUntil()` | variadic token kinds, which no named argument may precede | lists, so every call with three or more arguments names them (§30) |
| Lexer | `<>` an error, `<?=` read as `<?` and `=`, `<?PHP` a short tag, `.5` a concatenation and an integer, the newline after a close tag left in the inline HTML | `TokenKind::NotEqual`, `TokenKind::OpenTagWithEcho` (an echo statement), `TokenKind::OpenTag` in any case, a float, and a close tag that takes that newline as PHP's does |
| Trait conflict rules | skipped by the parser, so the printer dropped them | `TraitPrecedenceNode` and `TraitAliasNode`, which `NodeKind` already declared; printed back |
| `PrettyPrinter` | dropped the `&` of `fn&($x) => $x`; printed `use function a, function b;` | prints the `&`; a plain use list names its type once; a newline after every close tag it writes |
| Tests | the oracle suites under `tests/Conformance`, outside mutation testing | under `tests/Integration`; `tests/Conformance` holds the Spec checks |

`tests/Integration/ConstructsOracleTest` keeps the fixture honest: it
parses through every pass without a diagnostic, its tree equals the
recorded `tests/Fixtures/constructs.dump`, and nikic/php-parser builds the
same AST from the reprint as from the source.

## Consequences

### Positive

- No mutable static state: parsers in one long-running worker share
  nothing but constants.
- A cache hit can no longer be another source's tree, and the bridge's keys
  work with any compliant PSR-16 cache.
- The documented visitor contract, event and streaming behaviour hold.
- Every construct of the fixture parses, binds, checks and reprints.

### Negative

- Breaking changes before the first release: `BuiltinRegistry::has()` is
  an instance method and `register()` is gone; three `ParseConfig`
  parameters, `TokenBuffer`, `TokenCursor::skipTrivia()` and three token
  kinds are removed; `emitPassCompleted()` takes a `PassKind`;
  `ErrorRecovery::recover()` takes a list. Code written against the 4.1.0
  tarball adapts once.
- `AstCache` keeps its sources alive while their trees are cached; PHP
  shares the strings, and a source is small next to its tree.
- `NodeTraverser` rebuilds parents through reflection, the one place the
  package creates a node without its constructor.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Keep the static tables behind `$built` | mutable static state, which §5 forbids; a constant needs no guard and no branch |
| Keep `ParseConfig::$incremental` for a future incremental mode | a flag that does nothing invites callers to rely on it; it can return with the mode |
| xxh128 keys for `AstCache` | still not collision resistant against crafted input; the source string costs little next to its tree |
| A read-only `NodeTraverser` | gives up the replacement contract that `NodeVisitor` documents; the rebuild touches only ancestors of replacements |
| Strip positions in the formatter instead of in the messages | the LSP bridge shows messages verbatim, and every new message would have to follow a convention no check enforces |

## References

- KaririCode Specification V4.3.3 §5, §17, §30.
- PSR-16 §1.2 (key characters); PSR-14 (listener providers).
- ADR-002, ADR-004, ADR-006, ADR-008, ADR-009 (amended here), ADR-010,
  ADR-011.
- `tests/Integration/ConstructsOracleTest.php`, `tests/Fixtures/constructs.php`.
