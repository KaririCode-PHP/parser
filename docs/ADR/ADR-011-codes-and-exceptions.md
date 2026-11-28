# ADR-011: Block 9500–9999 and Exceptions on the kariricode/exception Family Bases

## Status

Accepted — V4.1.0

## Date

2026-11-28

## Context

The 4.1.0 review declared 9000–9999 for the parser, numbered its
diagnostics by pass from 9000 (lexer 9000–9099 up to grammar 9400–9499) and
kept 9500–9999 in reserve. Its exceptions were a non-final
`ParserException`, an SPL `RuntimeException`, with four subclasses —
`LexerException`, `SyntaxException`, `SemanticException`, `TypeException` —
and messages that quoted nothing. Two factories were thrown by any code:
`ParserException::internalError()` (9500) for an expression parser without
its statement context, and `ParserException::duplicateGrammar()` (9400);
the subclasses and `unsupportedPhpVersion()` (9501) never were, because
syntax and semantic errors are diagnostics (ADR-002).

The registry of record, CODE-BLOCKS.md of kariricode/exception, gives other
components codes in 9000–9499 and proposes 9500–9999 for this package under
the prefix PS, with the passes moved by +500. KaririCode Specification
V4.3.3 §8.4 asks every concrete exception to extend the kariricode/exception
base of exactly one kariricode/contract family and to carry a case of the
component's code table.

### Prior Art

- kariricode/i18n ADR-I18N-008 and kariricode/runtime ADR-008: a marker
  interface per package, the family bases, `quote()` for identifiers.

## Decision

1. Every diagnostic code moves by +500: lexer 9500–9599, syntax 9600–9699,
   binder 9700–9799, type checker 9800–9899, grammar and plugins
   9900–9989. 9990–9999 hold pipeline exceptions. `DiagnosticBag` asserts
   the new block.
2. `Exception\PsCode` is the code table of the exceptions: prefix `PS`,
   block 9500–9999, `GrammarDuplicateId` (9900, the code of the diagnostic
   of the same failure) and `MissingStatementContext` (9990, formerly 9500).
3. `ParserException` becomes the marker interface every exception
   implements, with `$errorCode`, so a `catch` written for 4.1.0 still
   covers the package.
4. `ConfigurationException` (Configuration family, an
   `InvalidArgumentException`) is the one concrete exception:
   `duplicateGrammar()` quotes the grammar identifier, and
   `missingStatementContext()` replaces `internalError()`, whose caller
   passed that one message. Messages start with `[PS_<code>]`.
5. The exceptions no code threw are removed. Their numbers were diagnostic
   codes and stay with the diagnostics; 9501 is retired with
   `unsupportedPhpVersion()`.
6. The block is declared in `extra.kariricode.error-code-range`
   (`PS 9500–9999`); kariricode/contract and kariricode/exception become the
   package's runtime dependencies.

## Consequences

### Positive

- No code of the parser collides with another component; diagnostics and
  exceptions share one block and one registry entry.
- The exceptions that remain are the failures that happen, each with a
  family, a code and a quoted identifier.

### Negative

- Every diagnostic code changes before the first release: suppression lists
  and CI annotations written against 4.1.0 must add 500.
- The package gains two runtime dependencies, interfaces and exception
  bases only.
- The registry still lists the block as proposed; kariricode/exception's
  CODE-BLOCKS.md must record the claim.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Keep 9000–9999 | other components hold codes in 9000–9499 |
| One enum for diagnostics and exceptions | `DiagnosticCode` is integer API used by every pass and by the LSP bridge; an enum would change every call site for no gain to the diagnostics |
| Keep the never-thrown exceptions for future use | dead API that suggests syntax errors throw, which ADR-002 rules out |
| A Runtime-family exception for the missing context | the context is part of how the parser is wired, which is configuration |

## References

- KaririCode Specification V4.3.3 §8.4.
- kariricode/exception 2.0: CODE-BLOCKS.md, `ConfigurationException`.
- SPEC-001 (code ranges), ADR-002 (diagnostics, not exceptions).
- kariricode/i18n ADR-I18N-008, kariricode/runtime ADR-008.
