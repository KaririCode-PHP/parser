# Evidence-Driven Performance Engineering

Living technical e-book documenting the KaririCode Parser and DevKit case study (Portuguese title of editions 0.1–0.2: *Engenharia de Performance Orientada por Evidências*). Editions 0.1 and 0.2 are Portuguese DOCX files in the author's ChatGPT Library folder `KaririCode Parser/E-book/`. From edition 0.3 the book is written in English as an editable Claude doc, exportable to DOCX and PDF. This repository index records versions and evidence without adding document binaries to the production branch.

| Edition | Scope |
|---|---|
| 0.1 | 27 chapters, 34 pages: fundamentals, experimental method, parser architecture, CI/mutation, negative results and templates. |
| 0.2 | 35 pages: PR141 shard-local MSI failure, boundary tests, shared-declaration rejection, evidence E15–E17. |
| 0.3 | English. The indexed native path of PR #145: five strategies, measurement method, cost of the quality gates, negative results, status, and runnable comparison code in [`examples/`](examples/). |

## Evidence for 0.3
- [PR #145](https://github.com/KaririCode-PHP/parser/pull/145): ADR-014 and SPEC-004 §5.2 in the branch; equivalence 828/828 files, budget checkpoints 554/554, lexer differential 22,260 files and 6,000 fuzzed inputs.
- Comparison examples: [`examples/README.md`](examples/README.md).

## Evidence for 0.1–0.2
- [PR #141](https://github.com/KaririCode-PHP/parser/pull/141)
- [CI failed local mutation gate](https://github.com/KaririCode-PHP/parser/actions/runs/46737915013)
- [Correction 7e1a3de](https://github.com/KaririCode-PHP/parser/commit/7e1a3de5d13699159b9d00ee17bd837fd8a05fea)
- [Current CI](https://github.com/KaririCode-PHP/parser/actions/runs/46741195761)
- [Shared declaration benchmark](https://github.com/KaririCode-PHP/parser/actions/runs/46738240896)

## Editorial protocol
On each requested engineering round, preserve the previous DOCX, issue a new version, update confirmed and pending statuses, record negative results and cite exact revisions/runs. Never claim a merge or mutant kill before verification. See the [evolution checklist](../quality/parser-evolution-checklist.md).

## Pending for edition 0.4 — H.2.6

Editorial evidence registered on 2026-12-02 (no new DOCX edition yet): [H.2.4–5 record](https://github.com/KaririCode-PHP/parser/blob/a542bb9cf85be753faa95bcc6a9e44b627ce57fa/docs/quality/perf-h24-utf8-record.md), [production integration record](https://github.com/KaririCode-PHP/parser/blob/f2a0a27142075c4287b9c5227c7428c7aa3600f2/docs/quality/perf-h26-integration-record.md), [preflight](https://github.com/KaririCode-PHP/parser/actions/runs/46842521584), [public API benchmark](https://github.com/KaririCode-PHP/parser/actions/runs/46842522089). Discuss output-equivalent specialization, bounded temporary memory, batch versus request P95, and why an experimental result is not a production acceptance certificate. Include final gate outcomes in the next editable edition.
