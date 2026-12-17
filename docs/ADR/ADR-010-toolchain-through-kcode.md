# ADR-010: Quality Gates through KaririCode Devkit, with the Root Configs

## Status

Accepted — V4.1.0

## Date

2026-11-28

## Context

The 4.1.0 review ran PHPUnit 11.5 and PHPStan 2 at level 9 on `src` from
`require-dev`, had no Psalm, PHP-CS-Fixer configuration, mutation testing,
complexity gate, secret scan or CI workflow, and kept `composer.lock` out
of the repository. Its own measurements — the corpus parse, the
differential test against nikic/php-parser, the round trip and the
recovery benchmark — run through `composer quality`.

KaririCode Specification V4.3.3 §29.1 names eight gates: tests, the
conformance suite, PHPStan at level max, Psalm at error level 1, PER Coding
Style, the §13 complexity budgets (cyclomatic ≤ 10, cognitive ≤ 15,
nesting ≤ 3, parameters ≤ 4), mutation testing with MSI ≥ 80, and
security. The ecosystem runs them through KaririCode Devkit: kcode 1.2.x
installs the versions pinned in `devkit.php` into `.kcode/`, with a lock of
its own, and runs the configs a component commits when `devkit.php` sets
`'root_configs' => true`.

### Prior Art

- KaririCode Devkit 1.2.2 (`kcode init`, `kcode test`, `kcode run`).
- kariricode/event-dispatcher ADR-009, kariricode/i18n ADR-I18N-007 and
  kariricode/runtime ADR-007: the same move, with the shared
  `tools/complexity.php`, `tools/sbom.php` and secret scan.

## Decision

| Item | Before | Now |
|---|---|---|
| Tools | `require-dev`: PHPUnit, PHPStan, PHP-CS-Fixer | `devkit.php`: PHPUnit 11.5.56, PHPStan 2.3.7 with phpstan-strict-rules 2.1.2, phpstan-phpunit 2.1.4 and tomasvotruba/cognitive-complexity 1.2.0, Psalm 6.19.1, PHP-CS-Fixer 3.95.27, Infection 0.35.5 |
| `require-dev` | the tools and nikic/php-parser | nikic/php-parser only: the oracle of the precedence, round-trip and differential tests |
| `composer.lock` | absent | committed, resolved from Packagist with a clean Composer home; `export-ignore` |
| Style | no configuration | PER Coding Style 3.0 (`@PER-CS3.0`), the version php-cs-fixer implements of the 3.1 the Spec pins (E-046), on `src`, `tests` and `tools` |
| PHPStan | level 9 on `src` | level max on `src` and `tests`, with the strict, PHPUnit and cognitive rules; `tests/Fixtures` holds PHP the parser reads, not code that runs, and is excluded |
| Psalm | none | error level 1 on `src`, no baseline, `#[\Override]` required |
| Complexity | none | `tools/complexity.php` over `src`; 38 accepted breaches, below |
| Mutation testing | none | `composer mutation` through kcode: MSI ≥ 80 and covered MSI ≥ 80 (the Spec's floor) |
| `composer security` | none | `composer validate --strict`, the audit of the runtime lock and of `.kcode/composer.lock`, the secret scan and its self-test |
| CI | none | the gates on PHP 8.4 with pcov, kcode pinned by version and SHA-256; the suites on PHP 8.5 with the lowest versions the constraints allow; dependency review on pull requests |
| `extra` | `kariricode.error-code-range` 9000-9999 and `arfa` with `error-codes` | `kariricode`: `arfa` 1.3 level 1, `asvs` 5.0 level 2, `spec` 4.3.3 (the error-code range follows the review of the codes); `branch-alias` `4.x-dev` |
| `composer quality` | the corpus tools | unchanged, beside the gates |

The first measurement found 139 PHPStan errors (103 dynamic calls to
PHPUnit's static assertions, 6 methods over the cognitive limit, 30 in the
tests and their fixture), 281 Psalm errors (254 missing `#[\Override]`),
104 files off PER-CS 3.0 and 46 breaches of §13. The commit that records
this decision fixes them without changing behaviour where it can:

- Psalm adds the 254 attributes; PHP-CS-Fixer formats the 104 files; tests
  call PHPUnit's assertions statically.
- `TokenCursor` keeps its end-of-file token per instance instead of in a
  static property, and accepts only tokens from its generator;
  `SymbolTable` keeps the global scope apart from the nested ones, so an
  unbalanced `exitScope()` can no longer remove it; `PhpLexer` initialises
  its state; the pass timings go through one float helper;
  `empty(...)` and `eval(...)` are built without spreading a tuple.
- `PhpParser::parseUse()` reads group items and aliases in helpers;
  `NameBinder::visit()` dispatches namespaces and declarations to methods
  of their own; `PhpTypeChecker` checks hooks per owner and per hook;
  `ExpressionParser::parseMatch()` reads arm conditions in a helper and
  `isAssignable()` is a match.

The 38 breaches left are listed with their reasons in
`tools/complexity-baseline.json`:

- the lexer's hot path (7): its scanners branch inline over the bytes and
  pass positions as integers, which ADR-005 measured; the same four
  scanners are the only PHPStan cognitive-complexity exceptions;
- the AST node constructors (18): every parameter is a promoted readonly
  child or attribute, but the base `Node` keeps a mutable attribute bag for
  `withAttribute()`, so the classes cannot be declared readonly and the
  parameter-object exemption does not apply;
- dispatch over the AST or the grammar (13): the pretty printer, the
  type checker's contravariance rule, string interpolation, the Pratt loop,
  the pipeline and class-like headers.

## Consequences

### Positive

- The same gates, commands and versions as the other components; both
  locks are audited, and Psalm runs at level 1.
- Mutation testing measures the suites for the first time.

### Negative

- `composer install` alone does not bring the tools; contributors install
  kcode once (CONTRIBUTING.md).
- 38 accepted breaches: the baseline may only shrink, and each entry names
  why it stays.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Keep the tools in `require-dev` | their dependencies enter the component's lock and audit surface, and versions drift between components |
| Split the lexer's scanners | a call per byte or per token on the path ADR-005 optimised, for a metric |
| Make `Node` immutable with a separate attribute map | every pass that annotates the tree would change, for the parameter count of the constructors |
| Analyse `tests/Fixtures` | it is input to the parser, written to exercise PHP 8.4 syntax, not code that runs |

## References

- KaririCode Specification V4.3.3 §13, §19, §24, §25, §29, §31, §32; errata E-045, E-046.
- KaririCode Devkit 1.2.2: https://github.com/KaririCode-PHP/devkit/releases/tag/v1.2.2
- ADR-005 (lexer hot path).
- kariricode/event-dispatcher ADR-009, kariricode/i18n ADR-I18N-007, kariricode/runtime ADR-007.
