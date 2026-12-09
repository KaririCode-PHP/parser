# Chapter 7 — Competitive Audit, Conformance & Responsible Claims (`PR #194`, `PR #198`)

> **Core thesis:** A parser is only "faster" when it parses the same language, produces equivalent diagnostics and positions, passes conformance oracles, and reports uncertainty honestly instead of hiding weak corpora behind averages.

---

## 7.1 Scope of the Competitive Audit

KaririCode Parser was audited across **three frozen real-world corpora** (`nikic/php-parser`, `Symfony`, `KaririCode Own`) and **nine runtime lanes** (PHP `8.4.28`, `8.5.13`, `8.6.0` × `Plain`, `OPcache`, `Tracing JIT`) against selected pure-PHP competitors:

- `kariricode/parser` (recursive-descent Pratt + columnar native path + full PHP 8.4–8.6 grammar + optional semantic passes).
- `nikic/php-parser` (pinned ADR-021 commit `95d3450d`, generated LALR state machine).
- `microsoft/tolerant-php-parser` and `phpactor/tolerant-php-parser` (tolerant CST parsers; reported separately where grammar acceptance differs on PHP 8.4–8.6 constructs).

Native/C implementations (`PhpToken::tokenize()`, `php-ast`, Tree-sitter PHP) are reported in a separate Tier B table because native C extensions and full pure-PHP AST parsers have fundamentally different execution models.

---

## 7.2 Official CI Competitive Matrix (Post-PR #197, `4775254`, Run `#48275418223`)

Ratio of KaririCode time to nikic/php-parser (`< 1.000` favors KaririCode; fastest-sample CI protocol):

| Runtime | Own | nikic | Symfony | Leader |
|---|---:|---:|---:|---|
| **8.4 Plain** | `0.871` | `0.915` | `0.854` | **KaririCode (3/3)** |
| **8.4 OPcache** | `0.846` | `0.855` | `0.809` | **KaririCode (3/3)** |
| **8.4 Tracing JIT** | `1.073` | `1.103` | `1.046` | `nikic` |
| **8.5 Plain** | `0.909` | `0.955` | `0.865` | **KaririCode (3/3)** |
| **8.5 OPcache** | `0.853` | `0.905` | `0.829` | **KaririCode (3/3)** |
| **8.5 Tracing JIT** | `1.003` | `0.993` | `0.973` | **KaririCode (2/3; parity on Own)** |
| **8.6 Plain** | `0.859` | `0.927` | `0.810` | **KaririCode (3/3)** |
| **8.6 OPcache** | `0.871` | `0.906` | `0.826` | **KaririCode (3/3)** |
| **8.6 Tracing JIT** | `0.992` | `0.996` | `0.967` | **KaririCode (3/3)** |

**Headline tally on `main` (`4775254`):** **23 / 27** lowest observed minimum times (**18 / 18** non-JIT, **9 / 9** PHP 8.6, **5 / 9** Tracing JIT).

### Official OPcache Instruction Ratios (PHP 8.4.28)

| Corpus | KaririCode / nikic | Fewer Cachegrind instructions |
|---|---:|---:|
| nikic | 0.674156004 | 32.58% |
| Symfony | 0.673102166 | 32.69% |
| own | 0.677566438 | 32.24% |

Source: official post-197 CI [E1]. Path B candidate results do not belong in the production table.

## 7.3 Responsible Performance Claims vs Unsupported Claims

- Lowest observed minimum in 23/27 tested cells; 18/18 non-JIT, 5/9 tracing JIT and 9/9 PHP 8.6 cells. The runner uses five rounds and five samples and reports the minimum, not a paired confidence interval.
- Different job CPU models and grammar acceptance differences limit equal-workload and cross-run claims. The table's denominator is nikic; other competitors are separately measured. PHP 8.6 build commit/status must be recorded from the run metadata; version label alone is insufficient.
- The 4 MiB lifecycle measurements are historical and separate from this competition (Chapter 5). No new lifecycle or percentile audit is implied.

### Claims That Must NOT Be Made
- Do **not** claim KaririCode is universally faster in every configuration: `nikic` retains a lower observed minimum on all three PHP 8.4.28 Tracing JIT corpora.
- Do **not** compare KaririCode's full semantic pipeline (`NameBinder` + `PhpTypeChecker` + `ControlFlowBuilder`) against syntax-only parsers as equivalent workloads.
- Do **not** present fastest-sample CI observations (`min_ms`) as statistically proven superiority without an appropriate paired uncertainty analysis.

See [official CI snapshot and artifact E1](../REFERENCES.md); methodology references [R1–R4](../REFERENCES.md).
