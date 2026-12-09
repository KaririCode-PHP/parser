# Evidence-Driven Performance Engineering — Edition 1.0

Living technical e-book documenting the **KaririCode Parser & DevKit** performance engineering case study across PHP `8.4`, `8.5`, and `8.6` (Portuguese title of early editions 0.1–0.2: *Engenharia de Performance Orientada por Evidências*).

Starting with **Edition 1.0**, the canonical manuscript lives directly in this repository as clean, diffable Markdown chapters with Mermaid diagrams and 16 companion examples — keeping the Git tree free of binary DOCX/PDF files while allowing separate Pandoc export (Mermaid requires an appropriate renderer/filter; export is not tested here).

---

## Table of Contents (Edition 1.0)

| Chapter | Title | Key ADRs / PRs / Evidence |
|---|---|---|
| [Chapter 1](chapters/01-methodology-and-deterministic-gates.md) | Scientific Methodology & Deterministic Performance Gates | `ADR-017`, `ADR-021`, `SPEC-004 §5.15` |
| [Chapter 2](chapters/02-zend-vm-opcache-and-tracing-jit.md) | Zend VM, OPcache SSA & the Tracing JIT Execution Model | `ADR-022`, `SPEC-004 §5.13–§5.16` |
| [Chapter 3](chapters/03-indexed-native-path-and-columnar-soa.md) | The Indexed Native Path & Columnar SoA | `ADR-013`, `ADR-014`, PR #145, `SPEC-004 §5.1–§5.2` |
| [Chapter 4](chapters/04-algorithmic-cliffs-and-copy-on-write.md) | Hidden Algorithmic Cliffs & Copy-on-Write Traps | PR #191, PR #192, PR #195, `SPEC-004 §5.17, §5.24–§5.28` |
| [Chapter 5](chapters/05-memory-zend-mm-and-ast-lifecycle.md) | Memory Architecture, Zend MM Bins & the 12-Stage AST Lifecycle | `ADR-020`, PR #191–#193, `SPEC-004 §5.11, §5.17–§5.24` |
| [Chapter 6](chapters/06-solving-the-tracing-jit-paradox.md) | Investigating the Tracing JIT Paradox & Rejected Path B | `ADR-022`, PR #197, Path B (rejected candidate; identity counterexample) |
| [Chapter 7](chapters/07-competitive-audit-and-conformance.md) | Competitive Audit, Conformance & Responsible Claims | PR #194, PR #198, `docs/benchmarks/` |
| [Chapter 8](chapters/08-negative-results-and-anti-patterns.md) | Negative Results & Anti-Patterns (`ANTI-01` – `ANTI-15`) | `SPEC-004 §5.13–§5.30` |
| [Chapter 9](chapters/09-from-case-study-to-devkit-automation.md) | From Case Study to Automated Tooling (`kariricode/devkit`) | Proposed 30-rule taxonomy and seven commands |
| [Chapter 10](chapters/10-evidence-ledger-and-glossary.md) | Evidence Ledger, Reproducibility & Glossary | Complete PR #141 → PR #199 (Path B rejected) ledger |

---

## Runnable Companion Examples

The 16 numbered companion examples live in [`examples/`](examples/README.md), with an automated smoke-test runner ([`examples/smoke-test.sh`](examples/smoke-test.sh)) and process-isolated Tracing JIT benchmarking (`--isolated`).

```bash
# Verify every example against your local PHP 8.4 / 8.5 / 8.6 binary
./docs/ebook/examples/smoke-test.sh php .
```

---

## Edition History

| Edition | Date | Scope |
|---|---|---|
| `0.1` | 2026-11 | Portuguese DOCX (27 chapters, 34 pages): fundamentals, experimental method, parser architecture, CI/mutation, negative results. |
| `0.2` | 2026-11 | Portuguese DOCX (35 pages): PR #141 shard-local MSI failure, boundary tests, shared-declaration rejection, evidence E15–E17. |
| `0.3` | 2026-12-02 | English: indexed native path of [PR #145](https://github.com/KaririCode-PHP/parser/pull/145) (`ADR-014`, `SPEC-004 §5.2`) and initial examples `01`–`08`. |
| **`1.0`** | **2026-12-09** | **Canonical English Markdown in Git (`chapters/01–10`): full `PR #145 → PR #199 (Path B rejected)` arc (`ADR-015`–`ADR-022`, `SPEC-004 §5.3–§5.30`), 15 negative results (`ANTI-01`–`ANTI-15`), proposed `kariricode/devkit` `kcode perf:*` architecture, fixed examples `05`/`07`/`08`/`bench.php`, and 8 new companion examples (`09`–`16`) + `smoke-test.sh`.** |

---

## Editorial Protocol

On each engineering milestone, update the affected Markdown chapters, keep `examples/smoke-test.sh` green across PHP `8.4`, `8.5`, and `8.6`, preserve negative results, and cite exact revisions, PRs, and CI runs. Never claim a merge, speedup, or mutant kill before independent verification. See the [evolution checklist](../quality/parser-evolution-checklist.md) and [`SPEC-004`](../SPEC/SPEC-004-performance-optimisation-catalogue.md).

See [References](REFERENCES.md) for source provenance and evidence classification.
