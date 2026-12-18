# QD-V460-COMPLIANCE — kariricode/parser

- **Status: PENDING** for the next release after v4.15.0, 2026-12-11. Superseded before that release:
  5.0.0 declares Specification 4.8.1, and [QD-V480](QD-V480-COMPLIANCE.md) records its gates.
- **Standards** [Specification 4.6.0](https://github.com/KaririCode-PHP/specification/tree/v4.6.0) at 520a3fd, ARFA 1.3 level 1, ASVS 5.0 level 2.
- **Scope** Local migration checks for [PR #248](https://github.com/KaririCode-PHP/parser/pull/248), parser source at 94c8ef6. Record the final release SHA and CI artifacts before certification. The [4.3.3 record](QD-V433-COMPLIANCE.md) retains its historical verdict.

| Check | Command and budget | Local result |
|---|---|---|
| Declaration | `kcode spec:check`, zero failures or incomplete checks | 8 passed, zero warnings |
| Static analysis | `composer phpstan`, max, zero errors | Pending |
| Style | `composer cs-check`, PER-CS3x0, zero fixes | Passed on 616 files |
| Complexity | `composer complexity`, §13 and shrinking legacy baseline | Passed, 2,719 methods, 37 accepted breaches |
| Algorithmic cost | `composer perf-audit`, zero findings | 325 files, zero findings or exceptions |
| Instructions | `composer perf-cachegrind`, parser-nikic/opcache, +1% maximum | 485,955,735 vs 486,001,784 baseline, passed |
| Unit and integration | `composer test`, zero failures or warnings | Full suite passed, 4,372 tests, 188,190 assertions, 48 skipped |
| Coverage | `kcode test --coverage`, §19.5 floors | Pending |
| Mutation | `composer mutation`, project MSI and covered MSI ≥90% | Pending |
| Conformance | `composer test-conformance`, §29.2 | 67 passed, 20,564 assertions |
| Type coverage | `composer psalm`, level 1, zero errors | Pending |
| Security | `composer security`, §24 and review of provider evidence | Pending |

## Reproduction

Run `composer install` and `kcode init` using Devkit 1.8.0. The instruction lane used Debian x86-64 PHP 8.4.27 CLI, Valgrind 3.24.0 and the 268 files of locked nikic/php-parser v5.10.0. The adapter measures KaririCode syntax parsing with OPcache enabled and JIT disabled. Devkit subtracts two passes from three. The initial `kcode --no-docker perf:cachegrind --update-baseline` recorded the [absolute count](../../tools/quality/devkit-instructions.json). Run the comparison without the update flag. A different PHP version leaves this lane undecided. Review a new measurement before changing the baseline. ADR-021 separately guards relative instruction costs across all three frozen corpora.

The complexity baseline tracks existing debt only. Keep new code within the budgets. G2 content review and G3 independent P0 review remain open.
