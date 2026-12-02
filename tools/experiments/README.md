# Performance research tooling

These scripts are not library features, supported public APIs or required runtime dependencies. Composer autoload remains restricted to src/. Do not run untrusted serialized objects or arbitrary source code as PHP; the tools only parse source files.

## Retained executable research

- G.7: `php -d memory_limit=512M tools/experiments/differential-edits.php verify`; the reference and candidate modes and paired fresh-process reports are defined in `.github/workflows/perf-g7-fuzz.yml`. Install locked Composer dependencies first.
- G.8.4: `php tools/experiments/specialized-consumer-contract.php`; Linux cgroup v2/systemd budgets and fault tests are defined in `.github/workflows/perf-g84-consumers.yml`. Requires a disposable Linux environment with explicit privileges to create a bounded service. Do not substitute a soft estimate for memory.max. The specialized worker includes intentional fault injection for the test harness only.

The workflows are manually dispatchable; automatic push runs are limited to the consolidation preflight branch. They do not add to ordinary CI. Earlier experiments and rejected candidates are documented in [the decision ledger](../../docs/quality/performance-research-roadmap.md), with original immutable source heads. Existing production override corpus generator remains unchanged.

Never interpret a successful experimental run as release certification or a universal speed ranking.

### H.2.6 public LSP bridge

`perf-h26-lsp.yml` compares the public bridge with the frozen original implementation and earlier bounded prototype, using base source corpus and locked dependencies. Eight jobs, fail-closed performance gates; see `docs/quality/perf-h26-integration-record.md`. No routine main/PR benchmark or mutation changes.
