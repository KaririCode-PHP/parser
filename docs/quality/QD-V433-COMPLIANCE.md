# QD-V433-COMPLIANCE: kariricode/parser 4.1.0

- **Status: FAIL** (integral P0 acceptance not established; automated CI passed at the recorded revision; evidence cutoff 2026-12-01)
- **Historical baseline: PASS** (automated gates, 2026-11-28)
- **Date:** 2026-11-28
- **Component:** kariricode/parser 4.1.0; kariricode/contract ^2.11 (2.12.1 locked); kariricode/exception ^2.0.2 (2.0.2 locked)
- **Standards:** KaririCode Spec V4.3.3 §29 (gates) and §32 (supply chain); ARFA 1.3 level 1 (Core); OWASP ASVS 5.0 level 2
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

At the historical baseline, every automated gate of §29.1 passed locally (§1) and in CI: run
[46120811388](https://github.com/KaririCode-PHP/parser/actions/runs/46120811388)
passed the gates on PHP 8.4 (306 tests; 4,992 mutants, covered-code MSI
86 %) and the suites on PHP 8.5 with the lowest dependencies, at
`560672f`. The status turns FAIL if a gate fails. PASS covers the
automated gates (G1, G4, G5, G6); G3 needs a second reviewer (§8). No score is assigned (E-006). This is the first
quality record of the package; the 4.1.0 review of 2026-09-29 measured
PHPUnit, PHPStan and the corpus tools only (SPEC-003).

## Current evidence — 2026-12-01

On 2026-12-01, [CI run 46691549462](https://github.com/KaririCode-PHP/parser/actions/runs/46691549462) passed both PHP 8.4 composite gates and PHP 8.5 lowest-dependency tests at main revision `4652de33285b50ed08a01013cd2a30ac557cae9e`. Each full suite passed 1,979 tests and 126,894 assertions. Normal Infection generated 12,753 mutants: 11,607 test kills, 1,010 escaped, 80 errors, 41 timeouts and 15 skipped; covered MSI was 92.07% (threshold 90%), mutation coverage 100%. Dependency Review and optional diagnostics were skipped on this push; this is not release certification. See the [P0 acceptance ledger](p0-acceptance-ledger.md).

| Current obligation | Evidence / status |
|---|---|
| Normal automated gate | Pass, run 46691549462 on 4652de3 |
| Strict mutation | Historical diagnostic, run 46678973984 on 12e6852: 91.67% (5 s), 91.66% (15 s); both exits zero, residual mutants remain. Not integral certification. |
| Distributed mutation | Run 46689231946 on d0501c5: 333.628 s, six runners, MSI 92.07%, reference not compared; no acceptance substitution. |
| Dependency Review | Skipped on main push; PR-specific gate remains required. |
| Merge protection and G3 | Effective required checks not verified; independent review pending. |
| P0 certification | Pending: residual evidence, corpus, domain laws, all-node census and release conditions. |

## Previous evidence — 2026-11-30

PR #89, head `3405b80`, [run 46515350237](https://github.com/KaririCode-PHP/parser/actions/runs/46515350237): PHP 8.5 lowest dependencies passed 1,558 tests and 85,872 assertions; Dependency Review passed. PHP 8.4 gates were still running at cutoff. PR #85, [run 46494425634](https://github.com/KaririCode-PHP/parser/actions/runs/46494425634), recorded 89.48% MSI, below the strengthened P0 threshold of 90% for both MSI metrics. Later candidate scores are unconfirmed. The earlier Dependency Graph configuration failure was resolved; do not conflate its historical failure with a current dependency finding. The same-revision full gate, strict timeout diagnostics, domain verification and independent review remain required.

## Previous evidence — 2026-11-29

Main commit `b651984`, [run 46318995554](https://github.com/KaririCode-PHP/parser/actions/runs/46318995554): PHP 8.4 style, PHPStan max and Psalm 1 passed; isolated fuzzing and streaming checks passed. Both PHP 8.4 and PHP 8.5 suites failed one canonical-document-layout assertion (13 ADRs versus hard-coded 12). The canonical status marker also required correction. Mutation testing was not reached on this run. The corrective PR validates a growing sequential ADR inventory and restores the status marker; a new green run is required before changing this status to PASS.

The following results refer to PR #10 head `86d80dd`, merged into main
as `79eb071`. Source: [CI run 46318069372](https://github.com/KaririCode-PHP/parser/actions/runs/46318069372).

| Gate | Evidence | Status |
|---|---|---|
| PHP 8.5, lowest dependencies | 345 tests, 45,279 assertions; OK | pass |
| Isolated adversarial fuzzing | Linux watchdog and resource-cap gate | pass |
| Streaming memory and token equivalence | Both input sizes; JSON artifact | pass |
| PHP 8.4 composite gate | Style, PHPStan, Psalm, complexity, suites, mutation still running at evidence cutoff | unconfirmed |
| Dependency Review | Repository configuration does not support review | blocked |
| Security and SBOM | Previous run 46317680399 passed; current run unconfirmed at cutoff | historical pass only |

The earlier PR #10 run 46317680399 reported PHPStan success, two Psalm
MissingOverrideAttribute errors and two ARFA conformance failures. The
subsequent PHP 8.5 suite passed after correcting the docblocks and named
arguments; Psalm must still be confirmed on the corrected commit. No
updated mutation score or corpus coverage is inferred from the merge.

## 1. Historical gates (Spec V4.3.3 §29.1)

Measured locally on 2026-11-28 (§2).

| Gate | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Tests | `composer test` | all pass, no warning, notice, deprecation or risky test | 306 tests: unit 96, integration 181 (nikic/php-parser and the PHP 8.4 compiler as oracles, the construct fixture, three snapshots), conformance 29 | pass |
| Conformance | `composer test-conformance` | all pass | 29 tests: `ArfaConformanceTest` (26 rules, §3), `CodeBlockRegistryTest` 3 | pass |
| PHPStan | `composer phpstan` | level max on `src` and `tests`, strict and PHPUnit rules, cognitive complexity ≤ 15 | 0 errors; the four lexer scanners keep their cognitive-complexity exception (ADR-005, ADR-010) | pass |
| Psalm | `composer psalm` | level 1 on `src`, no baseline | 0 errors; 99.93 % of types inferred | pass |
| Coding standard | `composer cs-check` | PER-CS (E-045, E-046) | 0 of 184 files to fix | pass |
| Complexity | `composer complexity`, `composer phpstan` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4 per method of `src`; cognitive ≤ 15 (§13) | 914 methods; 38 accepted breaches with their reasons (ADR-010) | pass |
| Mutation | `composer mutation` | MSI ≥ 80 and covered-code MSI ≥ 80 (§19.4) | 4,991 mutants: 4,156 killed, 142 timed out, 27 errors, 666 escaped; MSI 86.66 %, covered-code MSI 86.66 % | pass |
| Security | `composer security` | valid manifest and lock, no advisory, no secret | manifest and lock valid; no advisories in the runtime lock or in `.kcode/composer.lock`; secret scan 0 findings (self-test ok) | pass |

Coverage with PCOV, suites `unit` and `integration`: lines 96.00 % (3,092 of 3,221), methods 93.30 % (836 of 896), classes 82.79 % (101 of 122).

The corpus measurements of SPEC-003 ran on the toolchain's `vendor/`
(6,514 files, 22.1 MB): every file parses and binds without a diagnostic,
0 node-count differences with nikic/php-parser, 748 / 748 interpolated
strings with the same parts, 6,514 / 6,514 reprints with the same nikic
AST; 1,200 invalid mutants, 0 crashes, 100 % and 99.8 % detected.

`composer sbom` wrote a CycloneDX 1.5 document with 2 runtime components
(kariricode/contract 2.12.1, kariricode/exception 2.0.2) and 116
development components marked `excluded`.

## 2. Environment and Metadata

| Item | Value |
|---|---|
| Runtime | PHP 8.4.28 CLI, PCOV |
| Toolchain | KaririCode Devkit 1.4.0 with the root configs and the `kariricode` quality profile (ADR-010): PHPUnit 11.5.56, PHPStan 2.3.7 with phpstan-strict-rules 2.1.2 and phpstan-phpunit 2.1.4, Psalm 6.19.1, PHP-CS-Fixer 3.95.27, Infection 0.35.10, tomasvotruba/cognitive-complexity 1.2.0 |
| Lock | `composer.lock` resolved from Packagist with a clean Composer home; no path repository |
| `extra.kariricode` (gate G4, errata E-044) | `arfa` 1.3 level 1, `asvs` 5.0 level 2, `spec` 4.3.3, `error-code-range` PS 9500–9999 |
| Error codes | `PsCode`, 2 exception codes (9900, 9990); `DiagnosticCode`, the diagnostic codes of the five passes in 9500–9989, prefix PS; CODE-BLOCKS.md of kariricode/exception lists the block as proposed (§8) |

## 3. Conformance Rules (§29.2)

`tests/Conformance/ArfaConformanceTest.php`; all 26 pass.

| Rule | Reference |
|---|---|
| Every source file is strict and declares exactly one named type | §25, PSR-4 |
| Docblocks meet the five comment criteria (C1 summary; Preconditions, Thread-safety, Side effects, Example, References) | §17 |
| Section markers are 72 columns wide (sources and tests) | §25 |
| Concrete classes are final | §5 |
| Value objects, events and attributes are final readonly | §5.2 |
| Readonly classes declare no property hooks, nor `readonly` again inside | E-040 |
| Class constants are typed | §25 |
| Inheritance inside the package is at most two levels deep | §18 |
| No type keeps mutable static state | §5 |
| Names and methods avoid the forbidden patterns (Interface suffix, Manager/Helper/Util, toArray/fromArray/jsonSerialize, magic accessors) | §18, E-001 |
| Regular expressions anchor the end with `\z` (the heredoc closer, a line search, exempt) | §24 |
| Call sites with three or more arguments name them (printf family and `Token::isOneOf()` exempt; in the syntax pass, private methods of the enclosing class and AST node constructors, ADR-022) | §30, E-043, ADR-022 |
| Contracts are interfaces | §5, §31 |
| `src` imports only its own types, kariricode/contract and kariricode/exception | ARFA 1.3 P4, §31 |
| Enums are pure unless an external contract reads the value (`PositionEncoding`, `PsCode`), with the justification written down | E-003 |
| Every directory is a namespace segment | PSR-4 |
| Public methods are not get/set accessors | §18 |
| Exception codes are unique and inside the reserved block | §8 |
| Diagnostic codes are unique and inside the reserved block | §8, SPEC-001 |
| Exceptions are built only by their named constructors | §8 |
| Every concrete exception belongs to exactly one contract family | §8.4 |
| `composer.json` declares the ARFA, ASVS and Spec versions; runtime dependencies are PHP, kariricode/contract and kariricode/exception | §29.3 G4, E-044, §31 |
| `composer.json` exposes the eight quality gates | §29.1 |
| Supply chain is pinned: lock committed, CI actions by commit SHA | §32 |
| Documentation follows the canonical layout: sequential ADR inventory (13 at the recorded revision) with the seven sections, this record, SECURITY.md sections, CHANGELOG headings | §17, §31 |
| Documentation and sources cite Spec V4.3.3 | §17 C5 |

`CodeBlockRegistryTest` checks that `PsCode` is a valid code table, that
CODE-BLOCKS.md of kariricode/exception gives this package its block and
prefix, and that every code sits in the documented sub-range of its pass.

## 4. Error Model (§8)

Syntax and semantic errors are diagnostics, never exceptions (ADR-002).
The package throws only for a parser set up wrongly: every exception
implements the marker `ParserException`, which declares `$errorCode`, and
the one concrete exception, `ConfigurationException`, extends the
Configuration-family base of kariricode/exception (ADR-011):
`duplicateGrammar()` (PS_9900, the code of the duplicate-grammar
diagnostic) and `missingStatementContext()` (PS_9990). `getCode()` is the
`PsCode` number; messages start with `[PS_<code>]` and quote the grammar
identifier. The 4.1.0 tarball's codes 9000–9999 moved by +500 before the
first release.

## 5. Security Controls (ASVS 5.0, level 2 declared)

| Control | Test |
|---------|------|
| Deep nesting is one error, not a crash | `ParserTest::testNestingDeeperThanTheLimitIsOneErrorNotACrash` |
| A long chain of operators is one error, not a crash | `ChainLimitTest::testAChainLongerThanTheLimitIsOneErrorNotACrash` |
| Errors are capped and follow-on errors demoted | `DiagnosticBagTest::testMaxErrorBudget`, `DiagnosticBagTest::testCascadeSuppression` |
| A cache hit is the tree of exactly that source; external keys are SHA-224 in the PSR-16 character set | `AstCacheTest::testAHitIsTheTreeOfExactlyThatSource`, `KaririCodeCacheBridgeTest` |
| A tree too deep to serialize stays out of the external cache | `KaririCodeCacheBridgeTest` |
| Symbol lookups never autoload; application symbols never count | `BuiltinRegistryTest` |
| Invalid code is reported, not accepted silently | `InvalidSyntaxTest`, `RecoveryRegressionTest` |
| No secrets committed | `kcode secret:scan` and its self-test |

SECURITY.md keeps the threat model, the residual risks and the supply-chain
controls.

## 6. Judgment Calls

| Topic | Decision | Reason |
|-------|----------|--------|
| Runtime dependencies | kariricode/contract and kariricode/exception only | interfaces and exception bases (§31); nikic/php-parser is a development oracle |
| Accepted complexity breaches | 38, listed with reasons in `tools/complexity-baseline.json` | the lexer's hot path (ADR-005), AST constructors whose parameters are promoted readonly children of a class that cannot be readonly, and dispatch over the AST (ADR-010) |
| Nesting and chain limits | 1024 levels of statements, and of expressions; 8192 operators on one path of an expression | PHP frees a tree recursively in C; within both limits the heaviest tree measured frees in 1.7 MiB, inside the 2 MiB of a Fiber (ADR-012) |
| Cache keys | the source text in-process, SHA-224 externally | a non-cryptographic hash lets crafted sources share entries (ADR-012) |
| Named arguments on variadic values | positional for the printf family and `Token::isOneOf()` | variadic values have no names (E-043); helpers whose variadic tail followed fixed parameters take lists instead (ADR-012) |
| Named arguments in the syntax pass | positional on calls to private methods of the enclosing class and to AST node constructors in `src/Lexer`, `src/Token` and `src/Parser` | PHP's tracing JIT compiles no argument passed by name; an erratum to §30 the maintainer approved on 2026-12-05 (ADR-022) |
| Oracle tests | `tests/Integration`, inside mutation testing | they parse whole programs against nikic/php-parser or the PHP binary; `tests/Conformance` holds the Spec checks |
| Mutation run | only the test cases covering a mutant, 5 s time-out | the lexer's loops make endless mutants; the covering cases finish in under 2 s |
| Mutation target | MSI ≥ 90 and covered MSI ≥ 90 | P0 strengthens the historical Spec floor of 80; full population, two workers, 5 s timeout |
| PER-CS 3.1 | checked with `@PER-CS3.0` | PHP-CS-Fixer 3.95 implements 3.0 (E-046) |

## 7. Mutation Testing

The table and analysis below are historical (2026-11-28). Current counts and gate policy are in the acceptance ledger. Historical explanations of surviving mutants are hypotheses, not current individual equivalence evidence.

| Measure | 2026-11-28, first run | 2026-11-28 |
|---------|-------|-------|
| Mutants | 4,886 | 4,991 |
| Detected (killed, timed out, errors, syntax errors) | 4,019 | 4,325 |
| Escaped | 867 | 666 |
| MSI | 82.26 % | **86.66 %** (gate: 80 %) |

Infection mutates the lines the suites cover and, through `composer
mutation`, runs only the test cases that cover each mutant; hence the
100 % mutation code coverage next to the 96.00 % line coverage of §1. The
first run, on the gates and the construct fixture, already passed; the
snapshots of the reprint, the tokens and the diagnostics, the live
interpolation oracle, the set-hook decisions and the LSP fields raised it.
The 142 time-outs are mutants that make a scanner loop endless; Infection
counts them as detected. The 666 escaped mutants, by area:

| Mutants | Where | Why they survive |
|---|---|---|
| 153 | `PhpLexer` | the positions `fragment()` computes for embedded expressions, which `StringInterpolation` replaces with its own; bounds checks that differ only on the source's last byte; column updates after tokens that start at column 0 in every test; tab and carriage-return whitespace |
| 126 | `PrettyPrinter` | the layout of constructs the fixture does not contain or prints at depth 1 only: standalone blocks, braced namespaces, `continue` with a level, attributes on interfaces, nested indentation |
| 107 | `StringInterpolation` | end-of-literal bounds where `<` and `<=` meet an empty part that `append()` drops; CRLF heredocs |
| 123 | `PhpParser`, `ExpressionParser` | timing arithmetic, which no test can measure exactly; flags of nodes no test reads (`TypeNode::isIntersection()` on unions, the `expected` kinds of an `ErrorNode`); recovery loops that end either way |
| 157 | the rest | recovery probes, the cursor's buffer bounds, the type checker's built-in list, LSP code units at line ends, AST accessors no test reads |

§8 keeps them open: each is killed by a test or documented as equivalent.

## 8. Open Items

| # | Item | Closes when |
|---|---|---|
| 1 | G3: independent review for P0 findings | a second reviewer signs off |
| 2 | CODE-BLOCKS.md on kariricode/exception's main records PS 9500–9999 as claimed (03485ab); the installed 2.0.2 still lists it as proposed | a kariricode/exception release ships the claim |
| 3 | 16 diagnostic codes are defined but no pass emits them (SPEC-001 §4.7) | each is emitted or stays reserved |
| 4 | 1,010 escaped, 80 errors, 41 timeouts, 15 skipped at 4652de3 | individual residual evidence, behavioral remediation or justified equivalence; strict certification |
| 5 | Release revision acceptance | exact release SHA passes all required gates; recorded normal CI is not sufficient for P0 |
| 6 | Dependency Review | configuration corrected; PR #89 passed; retain the required gate for each candidate |
| 7 | Cooperative limits do not preempt individual native operations or legacy semantic passes | host isolation and resource enforcement validated for the deployment |

Additional P0 obligations (AST census, full target-version conformance, abstract-domain laws, resource isolation, evidence and release) are tracked with stable identifiers in [P0 acceptance ledger](p0-acceptance-ledger.md). Historical sections remain historical, including toolchain/environment measurements.
