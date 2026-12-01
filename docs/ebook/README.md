# Engenharia de Performance Orientada por Evidências

Living Portuguese-language technical e-book documenting the KaririCode Parser and DevKit case study. Editable DOCX editions are stored in the author's ChatGPT Library folder `KaririCode Parser/E-book/`; this repository index records their versions and evidence without adding document binaries to the production branch.

| Edition | Scope |
|---|---|
| 0.1 | 27 chapters, 34 pages: fundamentals, experimental method, parser architecture, CI/mutation, negative results and templates. |
| 0.2 | 35 pages: PR141 shard-local MSI failure, boundary tests, shared-declaration rejection, evidence E15–E17. |

## Evidence
- [PR #141](https://github.com/KaririCode-PHP/parser/pull/141)
- [CI failed local mutation gate](https://github.com/KaririCode-PHP/parser/actions/runs/46737915013)
- [Correction 7e1a3de](https://github.com/KaririCode-PHP/parser/commit/7e1a3de5d13699159b9d00ee17bd837fd8a05fea)
- [Current CI](https://github.com/KaririCode-PHP/parser/actions/runs/46741195761)
- [Shared declaration benchmark](https://github.com/KaririCode-PHP/parser/actions/runs/46738240896)

## Editorial protocol
On each requested engineering round, preserve the previous DOCX, issue a new version, update confirmed and pending statuses, record negative results and cite exact revisions/runs. Never claim a merge or mutant kill before verification. See the [evolution checklist](../quality/parser-evolution-checklist.md).
