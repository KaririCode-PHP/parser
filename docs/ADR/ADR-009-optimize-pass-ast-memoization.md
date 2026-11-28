# ADR-009: Optimize Pass: AST Memoisation

## Status

Accepted

Amended by ADR-012 (4.1.0): `AstCache` is keyed by the source text, not by its xxh3 hash, so a hit is exact.

## Date

2026-09-29

**Deciders:** Walmir Silva  
**Related:** ADR-008 (AstCache), ADR-012 (exact keys)

## Context

`PassKind` declares five passes: Lex, Parse, Bind, TypeCheck, Optimize. Up to
4.0.1 `ParseConfig::$optimize` was read by nothing. IDEs, linters and CI
re-parse unchanged sources repeatedly, and Lex + Parse dominate the cost.

## Decision

Optimize is **memoisation of syntactically clean ASTs**, keyed by the source
through `AstCache` (bounded — ADR-008; keyed by the source text since
ADR-012, by its xxh3 hash before):

- the lookup happens before Lex; a hit skips Lex and Parse;
- an AST is stored only if Lex + Parse produced no diagnostic, so a hit
  never hides a syntax diagnostic;
- Bind and TypeCheck always run: their results depend on the configuration
  and on external resolvers;
- `passTimings['Optimize']` = lookup + store time, recorded only when the
  flag is on;
- nodes are immutable (readonly, attributes by clone), so results can share
  an AST; each result owns its `DiagnosticBag`.

## Consequences

- Positive: re-parsing an unchanged file costs one lookup.
  Measured with `php tools/quality/optimize.php` (median of 15, PHP 8.4.12):
  largest corpus file (58.1 KB) — full parse 38.7 ms, cache hit 0.006 ms.
- Scope: one `AstCache` per `PhpParser` instance (constructor argument),
  LRU with a default capacity of 32 sources; pass a shared instance to
  share it.
- Positive: diagnostics are identical with and without the flag
  (`tests/Unit/OptimizePassTest`).
- Negative: memory held by cached ASTs, bounded by the cache capacity.
- Neutral: invalid files are never cached.

## Alternatives Considered

| Option | Verdict |
|---|---|
| AST rewriting (constant folding, dead-code removal) | Rejected: tooling expects the tree to mirror the source |
| Caching the whole `ParseResult`, semantic diagnostics included | Rejected: stale when the resolver or configuration changes |
| Edit-based incremental re-parse | Complementary; stays in `IncrementalParser` (ADR-008) |

## References

- ADR-008 — incremental pipeline structures (AstCache)
- ADR-012 — corrections before the first release (exact cache keys)
