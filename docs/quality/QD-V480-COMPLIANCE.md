# QD-V480-COMPLIANCE: kariricode/parser

Quality record against KaririCode Specification 4.8.1 (§29.4), written from
measured runs: the CI run of `main` at `af1c7f9b7116b6b89f0af2ed5b6a800cc51d9167` (2026-12-18)
with the full mutation gate,
[run 50355672086](https://github.com/KaririCode-PHP/parser/actions/runs/50355672086),
on PHP 8.4.29 with KaririCode Devkit 1.9.0 (`kcode.phar`, SHA-256
`a60e91f4e53086d371afae19967cfca9de83092665de304c2cfe7f8d24176d4b`) and the
tools locked in `devkit.lock`, and the runs named in the rows below. The
component version is 5.0.0, released from this revision with this record
added.

**Status: PASS** — every §29.1 check that applies ran and passed.

**Standards:** Specification 4.8.1; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Code style | `composer cs-check` | 0 files to fix, @PER-CS3x0 | Found 0 of 630 files to fix | pass |
| Static analysis | `composer phpstan` | level max, 0 errors, no baseline | no errors | pass |
| Type coverage | `composer psalm` | error level 1, 0 errors, no baseline | no errors | pass |
| Complexity | `composer complexity` | §13 budgets; the baseline only shrinks | 2,855 methods within the §13 budgets of the Specification 4.8.0; 37 accepted breaches (`tools/complexity-baseline.json`) | pass |
| Algorithmic cost | `composer perf-audit` | 0 findings outside the baseline | 333 file(s), 0 finding(s), 0 accepted by the baseline | pass |
| Instruction counts | `composer perf-cachegrind` | parser-nikic/opcache within 1% of the baseline (§13.4) | 487,750,644 instructions per steady pass against main's 487,692,359 at `43cf4a2`, +0.01%, both counted on PHP 8.4.28 (local run, below) | pass |
| Instruction ratios | `tools/quality/performance-gate.py` (`performance.yml`) | each corpus within 1% of its ratio to nikic/php-parser (ADR-021) | nikic/php-parser's own corpus 0.6806 (baseline 0.6936, −1.88%), Symfony 0.6777 (0.6919, −2.05%), this package's frozen source 0.6821 (0.7019, −2.82%), PHP 8.4.29 (the Instruction gate job of [run 50352330372](https://github.com/KaririCode-PHP/parser/actions/runs/50352330372), on the same revision) | pass |
| Unit tests | `composer test` | every suite passes; failOn* set | 4,611 tests, 193,149 assertions; 76 skipped, the cases of the Zend 8.6 differential, which need a PHP 8.6 binary and run in the PHP 8.6 differential job of the same run | pass |
| Coverage | `kcode test --coverage` | §19.5: ≥ 90% of the domain, ≥ 80% overall | lines: `src/Core` 98.04% (14,637 of 14,930), all of `src/` 98.03% (14,886 of 15,185) (local run, below) | pass |
| Mutation | `composer mutation`, in ten shards (ADR-017) | MSI and covered MSI ≥ 90%; critical path ≤ 600 s, ≤ 4,500 runner-seconds | covered-code MSI 96.71% (strict 96.66%), mutation code coverage 100%; 24,173 mutants: 23,104 killed, 790 escaped, 188 skipped, 71 errors, 10 syntax errors, 10 timeouts; 450.8 s on the slowest of ten shards, 3,683.7 runner-seconds | pass |
| Security | `composer security` | no advisory in either lock; secret scan clean | no advisory in `composer.lock` or `.kcode/composer.lock`, secret-scan: 0 finding(s) | pass |
| Specification | `kcode spec:check` | 0 failed | passed (7 passed, 1 warning(s), 0 failed, 0 incomplete) | pass |
| Examples (§17.3) | `kcode docs:examples:run` | 0 failed | 44 examples: 35 passed, 0 failed, 9 illustrative not run (the Documentation examples job of the same run) | pass |

PHPStan and Psalm run without a baseline, and the `perf:audit` baseline is
empty. The warning of `spec:check` says that Devkit 1.9.0 checks against
the Specification 4.8.0 it embeds, while `composer.json` declares 4.8.1.

The same 4,611 tests pass on PHP 8.5.14 with the lowest dependencies the
constraints allow (193,147 assertions; the Tests job of the same run):
kariricode/contract 2.11.0, kariricode/exception 2.0.4 and
nikic/php-parser 5.6.2. The SBOM job writes 116 components (2 runtime,
1 development, 114 toolchain) and 218 dependency edges, with no
unresolved requirement.

The first run of this revision, on its push ([run 50352330349](https://github.com/KaririCode-PHP/parser/actions/runs/50352330349)),
met every quality threshold (MSI 96.66%) and failed the critical path,
657.9 seconds on its slowest shard: its plan read the mutation history of
2026-12-06, which has none of the paths of §31. A traced pilot on `main`
refreshed the history ([run 50352335160](https://github.com/KaririCode-PHP/parser/actions/runs/50352335160)),
and the run above planned with it. The aggregate budget is 4,500
runner-seconds from this release on (ADR-017): without the `test` prefix
of E-091, the filter of covering tests that Infection falls back to for a
mutant of the semantic engine takes PHPUnit about three times as long. A
mutant whose covering tests take Infection's five-second timeout or
longer is skipped, as ADR-017 records.

## Instruction counts

Devkit leaves a lane undecided when its baseline comes from another PHP
version, and the baseline of the 4.6.0 migration (486,001,784) was counted
on PHP 8.4.27. Both trees were counted again on PHP 8.4.28 in one
environment, with Valgrind 3.22.0 and OPcache without the JIT, as
`devkit.php` declares: main at `43cf4a2` 487,692,359 instructions per
steady pass, 5.0.0 487,750,644 (+0.01%), and
`tools/quality/devkit-instructions.json` now records 5.0.0's count.

The same comparison caught a regression on the way: moving the folders had
left the syntax-pass pattern of `ArfaConformanceTest` on `Lexer/`, `Token/`
and `Parser/`, the §30 erratum of ADR-022 matched no file, and the branch
had named the 352 calls the erratum keeps positional. A steady pass then
counted 504.1 M instructions (+3.36%), most of the difference in
`zend_handle_named_arg()`; with the erratum's scope back, the count is the
one above (ADR-024).

## Coverage

Measured on PHP 8.4.28 with PCOV 1.0.13-dev over the unit and integration
suites (`phpunit --coverage-php`), split by folder: the domain of §31,
`src/Core`, 98.04% of its lines; `ValueObject` 95.68%; every other folder
100% (`Contract` holds interfaces only).

## Reproduction

CI repeats the gates on each push to `main` and on each pull request
([run 50355672086](https://github.com/KaririCode-PHP/parser/actions/runs/50355672086)),
the instruction ratios on each push to `main` (`performance.yml`) and the
ten-shard mutation gate on release tags, weekly and when a change touches
more than 40 source files (ADR-017). `composer perf-cachegrind` repeats the
Devkit lane on PHP 8.4.28 and Valgrind; another PHP version leaves it
undecided. `kcode test --coverage` repeats the coverage row.

## Not automated

Open, not scored (E-006):

- G2: the content criteria C1–C5 of the documentation, beyond the examples
  that run.
- G3: a manual review for P0 issues.

## Open items

| Item | Owner |
|---|---|
| Signed tag for the release (§32.2) | author |
