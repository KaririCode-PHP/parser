# Documentation

## Guides

The guides follow the four needs of a reader: to learn, to get a task done,
to understand a design, and to look a fact up. Every PHP example in them runs
as written.

| Kind | Guide | What it gives you |
|---|---|---|
| Tutorial | [Build a checker for debugging leftovers](tutorials/first-checker.md) | A first program: parse, read the errors, walk the tree |
| How-to | [Report errors to an editor](how-to/report-errors-to-an-editor.md) | LSP diagnostics in the position encoding the editor chose |
| How-to | [Parse untrusted code](how-to/parse-untrusted-code.md) | Limits, cancellation and a parse in its own process |
| How-to | [Rewrite code](how-to/rewrite-code.md) | Edits at the positions of the tree, or a tree printed back |
| How-to | [Check code against a PHP version](how-to/check-for-a-php-version.md) | Target versions, deprecations, compile-time checks, a CI script |
| How-to | [Cache trees and observe parses](how-to/cache-and-observe-parses.md) | Memoisation, a shared cache, pass timings as events |
| Explanation | [How the parser works](explanation/how-the-parser-works.md) | The passes, the tree, the positions and the diagnostics |
| Explanation | [Why a broken file still has a tree](explanation/error-recovery.md) | Repairs, resynchronisation, cascades and their limits |
| Explanation | [What a version number promises](explanation/stability.md) | The three tiers and what Semantic Versioning covers |
| Reference | The docblocks of `src/`, published as the API reference of the [KaririCode portal](https://kariricode.org/) | Every public type and member |

## Usage, performance and evolution

- [Usage and integration guide](usage.md)
- [Official post-197 competition](benchmarks/jit-engineering-closure/OFFICIAL-CI.md)
- [Path B compatibility review and rejection](benchmarks/jit-engineering-closure/PATH-B-REVIEW.md)
- [Historical statistical audit](benchmarks/competitive-audit/README.md)
- [Performance engineering e-book](ebook/README.md)
- [Performance research roadmap](quality/performance-research-roadmap.md)
- [Parser evolution checklist](quality/parser-evolution-checklist.md)

## Architecture, specifications and quality

| Document | Topic |
|---|---|
| [ADR-001](ADR/ADR-001-pratt-tdop-expression-engine.md) | Pratt TDOP engine and PHP 8 precedence |
| [ADR-002](ADR/ADR-002-error-recovery-cpct-plus.md) | Error recovery and its measurement |
| [ADR-003](ADR/ADR-003-php84-property-hooks.md) | Property hooks AST |
| [ADR-004](ADR/ADR-004-builtin-registry-strategy.md) | Built-in registry and measured coverage |
| [ADR-005](ADR/ADR-005-lexer-hotpath-optimisations.md) | Lexer hot path |
| [ADR-006](ADR/ADR-006-pratt-engine-iife-elimination.md) | IIFE elimination |
| [ADR-007](ADR/ADR-007-diagnosticbag-o1-bucket-architecture.md) | DiagnosticBag buckets |
| [ADR-008](ADR/ADR-008-incremental-pipeline-o1-structures.md) | Incremental structures |
| [ADR-009](ADR/ADR-009-optimize-pass-ast-memoization.md) | Optimize pass |
| [ADR-010](ADR/ADR-010-toolchain-through-kcode.md) | Quality gates through KaririCode Devkit |
| [ADR-011](ADR/ADR-011-codes-and-exceptions.md) | Block 9500–9999 and the exception families |
| [ADR-012](ADR/ADR-012-corrections-before-the-first-release.md) | Corrections before the first release |
| [ADR-013](ADR/ADR-013-streaming-and-resource-budgets.md) | Streaming cursor, resource limits and semantic cancellation |
| [ADR-014](ADR/ADR-014-indexed-native-path.md) | Indexed native path |
| [ADR-015](ADR/ADR-015-comments-in-the-ast.md) | Comments and doc comments in the tree |
| [ADR-016](ADR/ADR-016-write-contexts-and-deprecations.md) | Write contexts and compile-time deprecations, by target version |
| [ADR-017](ADR/ADR-017-selective-mutation-in-routine-ci.md) | Selective mutation in routine CI |
| [ADR-018](ADR/ADR-018-compile-time-class-linking.md) | Compile-time class linking |
| [ADR-019](ADR/ADR-019-public-api-and-compatibility.md) | Public API surface, compatibility and deprecation |
| [ADR-020](ADR/ADR-020-lazy-span-positions.md) | Lazy span positions |
| [ADR-021](ADR/ADR-021-performance-locks.md) | Performance locks |
| [ADR-022](ADR/ADR-022-jit-friendly-syntax-pass.md) | JIT-friendly syntax pass |
| [ADR-023](ADR/ADR-023-compiled-code-cache-for-mutation-runs.md) | Compiled-code cache for mutation runs |
| [ADR-024](ADR/ADR-024-specification-4-8-1.md) | KaririCode Specification 4.8.1 in 5.0.0 |
| [UPGRADING](../UPGRADING.md) | What to change from one release to the next |
| [Experimental analysis](experimental-analysis.md) | The analysis engine of `KaririCode\Parser\Core\Semantic` |
| [Conformance](quality/conformance.md) | php-src's tests and popular packages compiled by Zend, per target |
| [Conformance report](quality/conformance-report.md) | Every disagreement with Zend, by message |
| [PHP 8.6 readiness](quality/php86-readiness.md) and [review](quality/php86-review.md) | Each PHP 8.6 change and the differential review of the target |
| [Mago differential](quality/mago.md) | Mago's verdicts on the conformance corpus, run by the maintainer |
| [SPEC-001](SPEC/SPEC-001-error-code-ranges.md) | Error codes |
| [SPEC-002](SPEC/SPEC-002-php84-property-hooks-grammar.md) | Property hooks grammar |
| [SPEC-003](SPEC/SPEC-003-arfa13-compliance-matrix.md) | ARFA 1.3 matrix and quality gates |
| [SPEC-004](SPEC/SPEC-004-performance-optimisation-catalogue.md) | Performance catalogue |
| [QD-V4120-COMPLIANCE](quality/QD-V4120-COMPLIANCE.md) | Gate results of 5.2.1 against Specification 4.12.0 |
| [QD-V4110-COMPLIANCE](quality/QD-V4110-COMPLIANCE.md) | Gate results of 5.1.0 against Specification 4.11.0 |
| [QD-V480](quality/QD-V480-COMPLIANCE.md) | Spec V4.8.1 migration and measurements |
| [QD-V460](quality/QD-V460-COMPLIANCE.md) | Spec V4.6.0 migration and measurements |
| [QD-V433](quality/QD-V433-COMPLIANCE.md) | Spec V4.3.3 quality record |
| [SECURITY](../SECURITY.md) | Threat model, ASVS 5.0, supply chain |
| [CONTRIBUTING](../CONTRIBUTING.md) | Development with kcode and the gates |

