# Contributing to KaririCode Parser

Part of the KaririCode Framework. Contributions follow **ARFA 1.3 (Level 1)**
and the **KaririCode Specification** that `composer.json` declares. A pull
request is mergeable only when `composer check` passes.

## Requirements

- PHP 8.4+ and Composer 2
- [KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`), the
  release that [ci.yml](.github/workflows/ci.yml) pins by version and SHA-256,
  installed once; pcov or Xdebug for mutation testing
- nikic/php-parser comes with `composer install`: the precedence,
  round-trip and differential tests use it as the reference oracle
- Valgrind and the PHP 8.4 CLI (`php8.4`, or the binary named in
  `PERF_PHP`) for the performance gate the pre-push hook requires

```bash
git clone https://github.com/KaririCode-PHP/parser.git
cd parser
composer install     # nikic/php-parser, the test oracle, from composer.lock
kcode init           # the toolchain of devkit.php, locked by devkit.lock, into .kcode/ (ADR-010)
git config core.hooksPath .githooks   # the checks required at push (ADR-021)
composer check       # cs-check, phpstan, psalm, complexity, the three suites, mutation
composer security    # validate, audit of both locks, secret scan, fail-closed tests
composer quality     # corpus parse, differential, round trip, recovery benchmark
composer fuzz-isolated # Linux: GNU timeout, prlimit and PHP heap caps
composer sbom        # CycloneDX artifact
```

## Quality Gates

| Gate | Command | Must report |
|---|---|---|
| Tests | `composer test` (`kcode test --testsuite=unit` for one suite) | OK, no warnings, notices, risky tests or deprecations |
| Conformance | `composer test-conformance` | OK |
| PHPStan, level max, strict and PHPUnit rules, cognitive complexity ≤ 15, `src` and `tests` | `composer phpstan` | `[OK] No errors` |
| Psalm, error level 1 | `composer psalm` | `No errors found!` |
| PER Coding Style | `composer cs-check` (`composer cs-fix` to apply) | 0 files to fix |
| Complexity (§13) | `composer complexity` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4; `tools/complexity-baseline.json` may only shrink |
| Instructions (§13.4) | `composer perf-cachegrind` on PHP 8.4.28 with Valgrind and OPcache | Within 1% of the reviewed Devkit baseline |
| Performance patterns | `composer perf-audit` | No quadratic loop findings in `src` |
| Mutation testing | `composer mutation` | MSI ≥ 80 and covered MSI ≥ 80 |
| Security | `composer security` | valid manifest and lock, no advisories in either lock, no secrets, the fail-closed tests OK |
| Isolated fuzzing | `composer fuzz-isolated` | zero failures, verified watchdog/resource caps |
| Streaming memory | `php tools/quality/streaming-memory.php <history\|window\|parse> 50000` | fresh process per mode; token equivalence and lower heap peak in window mode |
| SBOM | `composer sbom` | CycloneDX 1.5 written to `sbom.cdx.json` |
| Performance (ADR-021) | the pre-push hook, or `python3 tools/quality/pre-push.py --range origin/main HEAD` | the instruction ratio of each frozen corpus within 1 % of `tools/quality/performance-baseline.json`; a faster change records its ratios with `performance-gate.py update` in the same pull request |
| Documentation alone (ADR-021) | the pre-push hook, or `python3 tools/quality/pre-push.py --range origin/main HEAD` | a change to `docs/**` or the five root Markdown files alone runs no workflow; the hook runs the conformance suite's documentation tests and the secret scan, which must pass |

A surviving mutant is either killed with a test or documented as equivalent
in a mutation record of [docs/quality](docs/quality/), such as
[wave 5](docs/quality/mutation-escaped-record-wave-5.md).

## Code Standards

1. `declare(strict_types=1)` in every file; one class, interface or enum per
   file.
2. Concrete classes are `final`; value objects and configuration are
   `final readonly`; AST nodes are immutable and annotate through
   `withAttribute()`, which returns a copy.
3. No `toArray()`/`fromArray()`/`jsonSerialize()`, no Manager/Helper/Util
   names, no static mutable state.
4. Syntax errors are diagnostics, never exceptions: the parser reports
   through the `DiagnosticBag` and recovers (ADR-002).
5. A grammar change comes with an oracle test against nikic/php-parser or
   the PHP compiler, and `composer quality` shows no new false positive on
   the corpus.
6. The lexer's hot path changes only with a measurement (ADR-005).
7. Every class, interface, trait and enum says its tier in its docblock:
   `@api` (stable, under the compatibility promise), `@experimental`
   (public, may change in a minor) or `@internal` (ADR-019). A stable
   signature takes and returns stable types only; a change that breaks
   the promise waits for a major release, and a deprecation follows the
   policy of ADR-019 and has a note in `UPGRADING.md`
   (`ApiSurfaceTest` checks the tiers and the signatures).

### Documentation

- Each source file opens with a 72-column section marker naming its role.
- No tautological docs ("Gets the…", "Executes the…", "Represents a…") and
  no `{@inheritDoc}`.

### Testing

- Every behaviour change comes with a test; every bug fix with a regression
  test that fails on the previous code.
- Unit tests isolate one class; the conformance suites check precedence,
  invalid syntax, recovery, interpolation, property-hook rules and round
  trips against the oracle, and the ARFA 1.3 and Spec rules a tool can
  check.
- Resource or cursor changes need cancellation, exhaustion, reuse, token
  equivalence and retention regressions as applicable. Keep seeds and input
  sizes reproducible; RSS is distinct from PHP heap.

## Architecture Decisions

Read `docs/ADR/` before structural changes. New decisions get an ADR named
`ADR-NNN-title.md` with the sections Status, Date, Context (with Prior
Art), Decision, Consequences (Positive, Negative), Alternatives Considered
and References.

## Pull Request Process

1. Branch from `main`.
2. Write the failing test first.
3. Implement, then run `composer check`, `composer security` and the
   relevant differential, isolated fuzzing and performance gates.
   Dependency Review requires repository security features; do not mark an
   unavailable gate as passed. Record the commit and CI run in the quality record;
   a change to documentation alone runs no workflow, and the pre-push hook checks it.
4. Add an entry under `[Unreleased]` in `CHANGELOG.md`.
5. Reference the ADRs and SPEC sections your change touches.
